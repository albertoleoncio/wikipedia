<?php
require_once __DIR__ . '/bin/cli-guard.php';
require_once './bin/globals.php';
require_once 'WikiAphpi/main.php';

class UserCategoryCleanup extends WikiAphpiLogged
{
    /**
     * Removes eligible category links, leaving comments and literal-code tags untouched.
     *
     * @param string $text
     * @return array Execution counts and examples of affected pages.
     */
    private function removeArticleCategories($text)
    {
        $removed = [];
        $protectedPattern = '<!--.*?(?:-->|$)|<(nowiki|pre|source|syntaxhighlight)\b(?![^>]*\/\s*>)[^>]*>.*?(?:</\1\s*>|$)';
        $categoryPattern = '\[\[\s*(?:Categoria|Category)\s*:\s*(?![!])([^\]|]+)(?:\|[^\]]*)?\]\]';
        $callback = function ($match) use (&$removed) {
            if (!isset($match[2])) {
                return $match[0];
            }

            $removed[] = trim($match[2]);
            return '';
        };

        $newText = preg_replace_callback(
            '~' . $protectedPattern . '|(?m:^[\t ]*' . $categoryPattern . '[\t ]*(?:\r?\n|$))~isu',
            $callback,
            $text
        );
        if ($newText !== null) {
            $newText = preg_replace_callback(
                '~' . $protectedPattern . '|' . $categoryPattern . '~isu',
                $callback,
                $newText
            );
        }

        if ($newText === null) {
            throw new RuntimeException('Não foi possível analisar o wikitexto.');
        }

        return [$newText, $removed];
    }

    /**
     * Load a list of categories of articles with user-space pages by querying the categorylinks table.
     * 
     * @return array
     */
    private function getUserCategories()
    {
        
        $ts_pw = posix_getpwuid(posix_getuid());
        $ts_mycnf = parse_ini_file($ts_pw['dir'] . "/replica.my.cnf");
        $mysqli = new mysqli('ptwiki.analytics.db.svc.wikimedia.cloud', $ts_mycnf['user'], $ts_mycnf['password'], 'ptwiki_p');
        unset($ts_mycnf, $ts_pw);

        $query = "SELECT lt_title, count(*) AS `sum`
                FROM categorylinks
                LEFT JOIN page ON categorylinks.cl_from = page.page_id
                LEFT JOIN linktarget ON categorylinks.cl_target_id = linktarget.lt_id
                WHERE page_namespace = 2
                    AND lt_title NOT LIKE '!%'
                    AND lt_title NOT LIKE 'Usuário%'
                    AND lt_title NOT LIKE '''%'
                    AND lt_title NOT LIKE '\"%'
                    AND lt_title != 'Páginas_com_gráficos'
                GROUP BY lt_title
                ORDER BY `sum` DESC;";
        $stmt = $mysqli->prepare($query);
        $stmt->execute();
        $result = $stmt->get_result();
        $categories = [];

        while ($row = $result->fetch_assoc()) {
            $categories[] = $row['lt_title'];
        }

        return $categories;
    }

    /**
     * Get a list of user-space pages in a given category.
     * 
     * @param string $category
     * @return array
     */
    private function getUserPagesInCategory($category)
    {
        $params = [
            'action' => 'query',
            'list' => 'categorymembers',
            'cmtitle' => "Categoria:$category",
            'cmnamespace' => 2,
            'cmlimit' => 'max',
        ];

        $result = $this->see($params);
        $pages = [];

        if (isset($result['query']['categorymembers'])) {
            foreach ($result['query']['categorymembers'] as $member) {
                $pages[] = $member['title'];
            }
        }

        while (isset($result['continue']['cmcontinue'])) {
            $params['cmcontinue'] = $result['continue']['cmcontinue'];
            $result = $this->see($params);

            if (isset($result['query']['categorymembers'])) {
                foreach ($result['query']['categorymembers'] as $member) {
                    $pages[] = $member['title'];
                }
            }
        }

        return $pages;
    }

    /** 
     * List manual review requests already made to avoid duplicates.
     * 
     * @return array
     */
    private function getManualReviewRequests()
    {
        // Get section titles from the "Café dos categorizadores" page
        $params = [
            'action' => 'parse',
            'format' => 'json',
            'page' => 'Wikipédia:Café dos categorizadores',
            'prop' => 'toctada',
            'formatversion' => 2,
        ];
        $result = $this->see($params);

        $manualReviewRequests = [];
        if (isset($result['parse']['toctada'])) {
            foreach ($result['parse']['toctada'] as $section) {
                if (isset($section['line'])) {
                    if (preg_match('/Categorização incorreta de páginas de usuário: Categoria:(.+)/', $section['line'], $matches)) {
                        $manualReviewRequests[] = trim($matches[1]);
                    }
                }
            }
        }

        return $manualReviewRequests;
    }

    /**
     * Request manual review for a user page by adding a section to the "Café dos categorizadores" page.
     *
     * @param string $userPage
     * @param string $category
     * @return void
     */
    private function requestManualReview($userPage, $category)
    {
        $params = [
            'action' => 'edit',
            'title' => 'Wikipédia:Café dos categorizadores',
            'section' => 'new',
            'sectiontitle' => "Categorização incorreta de páginas de usuário: Categoria:$category",
            'text' => "<small>Esse é um pedido automático</small>\nUma ou mais páginas de usuário (tal como [[$userPage]]) contém categorias de artigos que não são apropriadas para páginas de usuário. " .
                    "Por algum motivo, não foi possível remover automaticamente as categorias, provavelmente porque ela foi transcluída de uma predefinição " .
                    "ou existe alguma restrição de edição. Solicita-se que um editor humano revise a página e remova as categorias de artigos, se apropriado. ~~~~",
            'token' => $this->getCsrfToken(),
        ];

        $this->edit($params['text'], null, true, "bot: Solicitando revisão manual para $userPage na categoria $category", $params['title']);
    }

    /**
     * Processes user-space pages
     *
     * @return array
     */
    public function run()
    {
        $categories = $this->getUserCategories();
        $report = [
            'categories_checked' => count($categories),
            'pages_checked' => 0,
            'pages_skipped' => 0,
            'pages_updated' => 0,
            'pages_unchanged' => 0,
            'updated_page_examples' => [],
            'manual_reviews_requested' => 0,
            'manual_review_examples' => [],
            'manual_reviews_already_requested' => 0,
        ];
        foreach ($categories as $category) {
            $userPages = $this->getUserPagesInCategory($category);
            foreach ($userPages as $userPage) {
                // Skip if page is a .js or .css page
                if (preg_match('/\.(js|css)$/i', $userPage)) {
                    $report['pages_skipped']++;
                    continue;
                }

                $report['pages_checked']++;
                $content = $this->get($userPage);
                list($newContent, $removedCategories) = $this->removeArticleCategories($content);

                if (!empty($removedCategories)) {
                    $revisionId = $this->edit($newContent, null, true, "bot: Removendo categorias de artigo em páginas de usuário (ver [[WP:TESTCAT]])", $userPage);
                    if ($revisionId === 0) {
                        $report['pages_unchanged']++;
                    } else {
                        $report['pages_updated']++;
                        if (count($report['updated_page_examples']) < 5) {
                            $report['updated_page_examples'][] = $userPage;
                        }
                    }
                    sleep(10); // Sleep to avoid hitting API limits
                } else {
                    // Categories not removed automatically. Request manual review.
                    // Check if the page already has a notice to avoid duplicates
                    $manualReviewRequests = $this->getManualReviewRequests();
                    if (!in_array($category, $manualReviewRequests)) {
                        $this->requestManualReview($userPage, $category);
                        $report['manual_reviews_requested']++;
                        if (count($report['manual_review_examples']) < 5) {
                            $report['manual_review_examples'][] = $category;
                        }
                        sleep(10); // Sleep to avoid hitting API limits
                    } else {
                        $report['manual_reviews_already_requested']++;
                    }
                }
            }
        }

        return $report;
    }
}

$api = new UserCategoryCleanup('https://pt.wikipedia.org/w/api.php', $username, $password);
$report = $api->run();
printf(
    "Resumo: categorias=%d; paginas_verificadas=%d; paginas_atualizadas=%d; sem_alteracoes_concorrentes=%d; exemplos_paginas=%s; paginas_js_css_ignoradas=%d; revisoes_manuais_solicitadas=%d; exemplos_revisao=%s; revisoes_ja_existentes=%d\n",
    $report['categories_checked'],
    $report['pages_checked'],
    $report['pages_updated'],
    $report['pages_unchanged'],
    implode(', ', $report['updated_page_examples']),
    $report['pages_skipped'],
    $report['manual_reviews_requested'],
    implode(', ', array_unique($report['manual_review_examples'])),
    $report['manual_reviews_already_requested']
);
