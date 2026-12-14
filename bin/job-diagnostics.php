<?php
require_once __DIR__ . '/job-monitor.php';
require_once __DIR__ . '/proposal-analyzer.php';

class JobDiagnostics
{
    public static function jobs(): array
    {
        $jobs = [];
        foreach (JobMonitor::jobs() as $id => $job) {
            $jobs[$id] = ['name' => $job['name']];
        }

        return $jobs;
    }

    public static function run(string $jobId): array
    {
        if (!isset(self::jobs()[$jobId])) {
            throw new InvalidArgumentException('Diagnóstico indisponível para a tarefa selecionada.');
        }

        $method = $jobId === 'eatuais' ? 'diagnoseCurrentEvents' : 'diagnose' . ucfirst($jobId);
        if (!method_exists(self::class, $method)) {
            throw new LogicException('O diagnóstico selecionado ainda não possui uma implementação.');
        }

        return self::$method();
    }

    private static function requestWiki(string $endpoint, array $params): array
    {
        $url = $endpoint . '?' . http_build_query($params);
        $curl = curl_init($url);
        if ($curl === false) {
            throw new RuntimeException('Não foi possível iniciar a consulta à API da Wikipédia.');
        }

        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_USERAGENT => 'Alberobot job diagnostics/1.0 (read-only)',
        ]);
        $response = curl_exec($curl);
        $httpStatus = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError = curl_error($curl);
        curl_close($curl);

        if ($response === false) {
            throw new RuntimeException('Falha ao consultar a API da Wikipédia: ' . $curlError);
        }
        if ($httpStatus !== 200) {
            throw new RuntimeException("A API da Wikipédia respondeu com HTTP {$httpStatus}.");
        }

        $data = json_decode($response, true);
        if (!is_array($data) || isset($data['error'])) {
            $error = $data['error']['info'] ?? 'resposta JSON inválida';
            throw new RuntimeException('Resposta inválida da API da Wikipédia: ' . $error);
        }

        return $data;
    }

    private static function wikipedia(string $endpoint, array $params): array
    {
        return self::requestWiki($endpoint, $params);
    }

    private static function getWikiText(string $endpoint, string $title): string
    {
        $data = self::wikipedia($endpoint, [
            'action' => 'query',
            'prop' => 'revisions',
            'titles' => $title,
            'rvprop' => 'content',
            'rvslots' => 'main',
            'format' => 'json',
            'formatversion' => 2,
        ]);
        $content = $data['query']['pages'][0]['revisions'][0]['slots']['main']['content'] ?? null;
        if (!is_string($content)) {
            throw new RuntimeException("Não foi possível obter o conteúdo de {$title}.");
        }

        return $content;
    }

    private static function getCategoryMembers(
        string $endpoint,
        string $category,
        int $limit = 100,
        ?int $namespace = null
    ): array
    {
        $members = [];
        $params = [
            'action' => 'query',
            'list' => 'categorymembers',
            'cmtitle' => $category,
            'cmprop' => 'title|timestamp',
            'cmlimit' => min($limit, 10),
            'format' => 'json',
            'formatversion' => 2,
        ];
        if ($namespace !== null) {
            $params['cmnamespace'] = $namespace;
        }

        do {
            $data = self::wikipedia($endpoint, $params);
            foreach ($data['query']['categorymembers'] ?? [] as $member) {
                $members[] = $member;
                if (count($members) >= $limit) {
                    break 2;
                }
            }
            $params['cmcontinue'] = $data['continue']['cmcontinue'] ?? null;
        } while ($params['cmcontinue'] !== null);

        return $members;
    }

    private static function result(string $jobId, string $page, array $summary, array $items = []): array
    {
        return [
            'job' => $jobId,
            'page' => $page,
            'checked_at' => gmdate(DATE_ATOM),
            'summary' => $summary,
            'items' => $items,
        ];
    }

    private static function diagnoseCurrentEvents(): array
    {
        $pageTitle = 'Wikipédia:Eventos atuais/Propostas';
        $wikitext = self::getWikiText('https://pt.wikipedia.org/w/api.php', $pageTitle);
        $proposals = self::parseProposals($wikitext);
        $counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0, 'not_pending' => 0, 'invalid' => 0];
        foreach ($proposals as $proposal) {
            $counts[$proposal['status']]++;
        }

        return self::result('eatuais', $pageTitle, $counts, $proposals);
    }

    private static function diagnoseEad(): array
    {
        $endpoint = 'https://pt.wikipedia.org/w/api.php';
        $data = self::wikipedia($endpoint, [
            'action' => 'expandtemplates',
            'text' => '{{Em destaque/listagem|{{Em destaque/contador}}}}',
            'prop' => 'wikitext',
            'format' => 'json',
        ]);
        $currentArticle = trim($data['expandtemplates']['wikitext'] ?? '');
        if ($currentArticle === '') {
            throw new RuntimeException('A API não retornou o artigo em destaque atual.');
        }

        $logPage = 'Usuário(a):AlbeROBOT/EAD';
        $lastArticle = trim(self::getWikiText($endpoint, $logPage));
        $updated = $currentArticle !== $lastArticle;

        return self::result('ead', $logPage, [
            'artigo_atual' => $currentArticle,
            'ultimo_registrado' => $lastArticle,
            'acao_prevista' => $updated ? 'Atualizar o registro do artigo em destaque.' : 'Nenhuma alteração necessária.',
        ], [[
            'article' => $currentArticle,
            'status' => $updated ? 'pending' : 'success',
            'reason' => $updated
                ? 'O artigo em destaque atual difere do último artigo registrado.'
                : 'O artigo em destaque já está registrado.',
        ]]);
    }

    private static function diagnosePotd(): array
    {
        return self::result('potd', 'Imagem do dia', [
            'estado' => 'desativado',
            'acao_prevista' => 'Nenhuma; o fluxo de publicação permanece comentado no script.',
        ], [[
            'article' => 'Publicação da imagem do dia',
            'status' => 'not_pending',
            'reason' => 'O script não executa a publicação enquanto o fluxo permanecer desativado.',
        ]]);
    }

    private static function diagnoseUrcold(): array
    {
        $endpoint = 'https://pt.wikipedia.org/w/api.php';
        $category = 'Categoria:!Ficheiros para eliminação semirrápida/dia ' . date('j', strtotime('-1 day'));
        $files = self::getCategoryMembers($endpoint, $category, 100);
        $items = [];
        $eligible = 0;
        $withoutTimestamp = 0;

        foreach (array_chunk($files, 50) as $chunk) {
            $data = self::wikipedia($endpoint, [
                'action' => 'query',
                'prop' => 'imageinfo',
                'titles' => implode('|', array_column($chunk, 'title')),
                'iiprop' => 'timestamp',
                'format' => 'json',
                'formatversion' => 2,
            ]);
            foreach ($data['query']['pages'] ?? [] as $page) {
                $title = $page['title'] ?? '(sem título)';
                $timestamp = $page['imageinfo'][0]['timestamp'] ?? null;
                if ($timestamp === null) {
                    $withoutTimestamp++;
                    $items[] = [
                        'article' => $title,
                        'status' => 'invalid',
                        'reason' => 'A API não retornou a data de envio do arquivo.',
                    ];
                    continue;
                }

                if (strtotime($timestamp) < 1306540800) {
                    $eligible++;
                    $items[] = [
                        'article' => $title,
                        'status' => 'pending',
                        'reason' => "Enviado em {$timestamp}; é anterior ao limite e seria marcado como modificado.",
                    ];
                } else {
                    $items[] = [
                        'article' => $title,
                        'status' => 'success',
                        'reason' => "Enviado em {$timestamp}; não atende ao critério de data do bot.",
                    ];
                }
            }
        }

        return self::result('urcold', $category, [
            'arquivos_na_categoria' => count($files),
            'elegiveis_para_edicao' => $eligible,
            'sem_data_de_envio' => $withoutTimestamp,
            'limite_de_analise' => 100,
        ], $items);
    }

    private static function diagnoseWorking(): array
    {
        $endpoint = 'https://pt.wikisource.org/w/api.php';
        $data = self::wikipedia($endpoint, [
            'action' => 'query',
            'list' => 'recentchanges',
            'rcnamespace' => 106,
            'rcprop' => 'title',
            'rclimit' => 'max',
            'rctoponly' => 1,
            'format' => 'json',
            'formatversion' => 2,
        ]);
        $indexes = [];
        foreach ($data['query']['recentchanges'] ?? [] as $change) {
            $parts = explode('/', $change['title']);
            if (isset($parts[1])) {
                $indexes[] = 'Index:' . substr($parts[0], 8);
            }
        }
        $indexes = array_slice(array_values(array_unique($indexes)), 0, 10);
        sort($indexes, SORT_STRING);
        $items = [];
        foreach ($indexes as $index) {
            $qualityData = self::wikipedia($endpoint, [
                'action' => 'query',
                'prop' => 'proofread',
                'generator' => 'proofreadpagesinindex',
                'gprppiititle' => $index,
                'format' => 'json',
                'formatversion' => 2,
            ]);
            $quality = ['x' => 0, '0' => 0, '1' => 0, '2' => 0, '3' => 0, '4' => 0];
            foreach ($qualityData['query']['pages'] ?? [] as $page) {
                if (isset($page['missing'])) {
                    $quality['x']++;
                } else {
                    $level = $page['proofread']['quality'] ?? null;
                    if ($level === null || !array_key_exists((string)$level, $quality)) {
                        throw new RuntimeException("Nível de revisão inesperado no índice {$index}.");
                    }
                    $quality[(string)$level]++;
                }
            }

            $items[] = [
                'article' => $index,
                'status' => 'pending',
                'reason' => 'O índice foi alterado recentemente; o bot recalcularia os níveis de revisão.',
                'details' => $quality,
            ];
        }

        return self::result('working', 'Predefinição:Progressos recentes', [
            'indices_recentes_encontrados' => count($indexes),
            'limite_de_indices' => 10,
            'destino' => 'Atualizar a tabela de progresso se o conteúdo calculado diferir do publicado.',
        ], $items);
    }

    private static function diagnoseSabiaque(): array
    {
        $endpoint = 'https://pt.wikipedia.org/w/api.php';
        $frequencyData = self::wikipedia($endpoint, [
            'action' => 'expandtemplates',
            'text' => '{{Wikipédia:Sabia que/Frequência}}',
            'prop' => 'wikitext',
            'format' => 'json',
        ]);
        $frequencyText = trim($frequencyData['expandtemplates']['wikitext'] ?? '');
        if (!is_numeric($frequencyText) || (int)$frequencyText < 43200) {
            throw new RuntimeException('A frequência publicada é inválida ou menor que o mínimo de segurança.');
        }

        $contributions = self::wikipedia($endpoint, [
            'action' => 'query',
            'list' => 'usercontribs',
            'ucuser' => 'SabiaQueBot',
            'uclimit' => 1,
            'ucprop' => 'timestamp',
            'format' => 'json',
            'formatversion' => 2,
        ]);
        $lastTimestamp = $contributions['query']['usercontribs'][0]['timestamp'] ?? null;
        if ($lastTimestamp === null) {
            throw new RuntimeException('Não foi possível localizar a última contribuição do SabiaQueBot.');
        }

        $deadline = strtotime($lastTimestamp) + (int)$frequencyText;
        $remaining = max(0, $deadline - time());
        $approvedPage = 'Wikipédia:Sabia que/Propostas/Aprovadas';
        $approvedSections = self::splitSections(self::getWikiText($endpoint, $approvedPage));
        $nomination = $approvedSections[1]['text'] ?? '';
        $hasNomination = preg_match('/\| ?texto *= ?([^\n]+)/', $nomination, $fact)
            && preg_match('/\'\'\'\[\[([^\]\|\#]*)|\[\[([^\|\]]*)\|\'\'\'[^\]\']*\'\'\'\]\]/', $nomination, $article);
        $canPublish = $remaining === 0 && $hasNomination;

        return self::result('sabiaque', $approvedPage, [
            'frequencia_segundos' => (int)$frequencyText,
            'ultima_publicacao' => $lastTimestamp,
            'tempo_ate_prazo_segundos' => $remaining,
            'proposta_aprovada_encontrada' => $hasNomination ? 'sim' : 'não',
            'fato' => $hasNomination ? trim($fact[1]) : 'não identificado',
            'artigo' => $hasNomination ? trim($article[1] !== '' ? $article[1] : $article[2]) : 'não identificado',
            'acao_prevista' => $canPublish
                ? 'Prazo cumprido; é necessário analisar o conteúdo aprovado antes de publicar.'
                : ($remaining > 0 ? 'Aguardar o prazo de publicação.' : 'Prazo cumprido, mas não há texto aprovado.'),
        ], [[
            'article' => 'Nova publicação',
            'status' => $canPublish ? 'pending' : ($remaining === 0 && !$hasNomination ? 'invalid' : 'success'),
            'reason' => $canPublish
                ? 'O prazo foi cumprido e há conteúdo na página de propostas aprovadas.'
                : ($remaining > 0
                    ? "Ainda faltam {$remaining} segundo(s) para o prazo."
                    : ($hasNomination
                        ? 'O conteúdo aprovado está pronto, mas ainda não chegou o prazo.'
                        : 'Prazo cumprido, mas não foi possível extrair uma proposta válida da página de aprovadas.')),
        ]]);
    }

    private static function diagnoseBlockbadnames(): array
    {
        $endpoint = 'https://pt.wikipedia.org/w/api.php';
        $categoryNames = [
            'notified' => 'Categoria:!Usuários com nomes impróprios notificados',
            'pending' => 'Categoria:!Usuários com nomes impróprios passíveis de bloqueio',
            'renamed' => 'Categoria:!Usuários renomeados aguardando nova análise',
        ];
        $members = [];
        $usernames = [];
        foreach ($categoryNames as $key => $category) {
            $members[$key] = self::getCategoryMembers($endpoint, $category, 50);
            foreach ($members[$key] as $member) {
                $usernames[] = preg_replace('/^.*?:/', '', $member['title']);
            }
        }
        $renameLog = self::wikipedia($endpoint, [
            'action' => 'query',
            'list' => 'logevents',
            'letype' => 'renameuser',
            'lelimit' => 'max',
            'format' => 'json',
            'formatversion' => 2,
        ]);
        foreach ($renameLog['query']['logevents'] ?? [] as $event) {
            if (isset($event['params']['newuser'])) {
                $usernames[] = $event['params']['newuser'];
            }
        }
        $usernames = array_values(array_unique(array_filter($usernames)));
        $blocked = [];
        foreach (array_chunk($usernames, 50) as $chunk) {
            $data = self::wikipedia($endpoint, [
                'action' => 'query',
                'list' => 'blocks',
                'bkusers' => implode('|', $chunk),
                'format' => 'json',
                'formatversion' => 2,
            ]);
            foreach ($data['query']['blocks'] ?? [] as $block) {
                $blocked[$block['user']] = true;
            }
        }
        $pendingLinks = [];
        $pendingTitles = array_column($members['pending'], 'title');
        foreach (array_chunk($pendingTitles, 50) as $chunk) {
            $data = self::wikipedia($endpoint, [
                'action' => 'query',
                'prop' => 'linkshere',
                'titles' => implode('|', $chunk),
                'lhprop' => 'pageid',
                'format' => 'json',
                'formatversion' => 2,
            ]);
            foreach ($data['query']['pages'] ?? [] as $page) {
                $hasRequest = false;
                foreach ($page['linkshere'] ?? [] as $link) {
                    if (($link['pageid'] ?? null) === 6286011) {
                        $hasRequest = true;
                        break;
                    }
                }
                $pendingLinks[$page['title']] = $hasRequest;
            }
        }

        $items = [];
        foreach (['notified', 'pending', 'renamed'] as $key) {
            foreach ($members[$key] as $member) {
                $title = $member['title'];
                $username = preg_replace('/^.*?:/', '', $title);
                $isBlocked = isset($blocked[$username]);
                $expired = isset($member['timestamp']) && strtotime($member['timestamp']) + 432000 < time();
                $status = 'success';
                $reason = 'Aguardar a próxima verificação.';
                if ($key === 'notified' && $isBlocked) {
                    $status = 'pending';
                    $reason = 'A conta está bloqueada; o bot removeria a categoria de monitoramento.';
                } elseif ($key === 'notified' && $expired) {
                    $status = 'pending';
                    $reason = 'A notificação tem mais de cinco dias; o bot faria uma edição nula para atualizar as categorias.';
                } elseif ($key === 'pending' && $isBlocked) {
                    $status = 'pending';
                    $reason = 'A conta já está bloqueada; o bot removeria a categoria de pendência.';
                } elseif ($key === 'pending') {
                    if ($pendingLinks[$title] ?? false) {
                        $reason = 'Já existe um pedido de revisão de nomes de usuário afluente.';
                    } else {
                        $status = 'pending';
                        $reason = 'Não está bloqueada e não há pedido afluente; o bot acrescentaria um pedido de bloqueio.';
                    }
                } elseif ($key === 'renamed') {
                    $reason = 'A página acompanha uma conta renomeada para nova análise; o bot verifica a existência de bloqueio.';
                    if ($isBlocked) {
                        $status = 'pending';
                        $reason .= ' A conta está bloqueada e pode receber a marcação de monitoramento.';
                    }
                }

                $items[] = [
                    'article' => $title,
                    'status' => $status,
                    'reason' => $reason,
                ];
            }
        }

        $alreadyMonitored = array_fill_keys(
            array_map(static function (array $member): string {
                return preg_replace('/^.*?:/', '', $member['title']);
            }, $members['renamed']),
            true
        );
        $newlyBlockedRenameCount = 0;
        foreach ($renameLog['query']['logevents'] ?? [] as $event) {
            $username = $event['params']['newuser'] ?? null;
            if (!is_string($username) || isset($alreadyMonitored[$username])) {
                continue;
            }
            if (!isset($blocked[$username])) {
                continue;
            }
            $newlyBlockedRenameCount++;
            $items[] = [
                'article' => "User talk:{$username}",
                'status' => 'pending',
                'reason' => 'A conta renomeada está bloqueada e ainda não está na categoria de monitoramento; o bot acrescentaria a marcação.',
            ];
        }

        return self::result('blockbadnames', 'Categorias de monitoramento de nomes impróprios', [
            'notificados' => count($members['notified']),
            'passiveis_de_bloqueio' => count($members['pending']),
            'renomeados' => count($members['renamed']),
            'novas_marcacoes_de_renomeados' => $newlyBlockedRenameCount,
            'eventos_de_renomeacao_analisados' => count($renameLog['query']['logevents'] ?? []),
            'limite_por_categoria' => 50,
            'limite_eventos_de_renomeacao' => 10,
        ], $items);
    }

    private static function diagnoseBlockcatch(): array
    {
        return self::result('blockcatch', 'blockcatch.php', [
            'estado' => 'indisponível',
            'acao_prevista' => 'Nenhuma análise executada: o arquivo blockcatch.php não existe nesta revisão do repositório.',
        ], [[
            'article' => 'Monitor de edições de IP',
            'status' => 'invalid',
            'reason' => 'Não é possível reproduzir o diagnóstico sem o script-fonte.',
        ]]);
    }

    private static function diagnoseBlockrequest(): array
    {
        $endpoint = 'https://pt.wikipedia.org/w/api.php';
        $pages = [
            ['Wikipédia:Pedidos/Notificações de vandalismo', 'block'],
            ['Wikipédia:Pedidos/Revisão de nomes de usuário', 'block'],
            ['Wikipédia:Pedidos/Proteção', 'protect'],
        ];
        $items = [];
        $openCount = 0;
        $closableCount = 0;
        foreach ($pages as [$page, $type]) {
            $sections = self::splitSections(self::getWikiText($endpoint, $page));
            foreach (array_slice($sections, 1, 10, true) as $section) {
                if (preg_match('/<!--\s*{{Respondido/', $section['text'])) {
                    continue;
                }
                $openCount++;
                $title = trim($section['title'], " =\t\n\r\0\x0B");
                $eligible = false;
                $reason = 'Pedido ainda aberto; não foi encontrado cumprimento verificável.';
                if ($type === 'block' && $title !== '') {
                    $data = self::wikipedia($endpoint, [
                        'action' => 'query',
                        'list' => 'blocks',
                        'bkusers' => $title,
                        'format' => 'json',
                        'formatversion' => 2,
                    ]);
                    $block = $data['query']['blocks'][0] ?? null;
                    if ($block !== null) {
                        $duration = ($block['expiry'] ?? 'infinity') === 'infinity'
                            ? PHP_INT_MAX
                            : strtotime($block['expiry']) - strtotime($block['timestamp']);
                        $eligible = $duration >= 90000;
                        $reason = $eligible
                            ? 'Conta bloqueada por pelo menos 25 horas; o bot fecharia o pedido.'
                            : 'Conta bloqueada, mas o prazo do bloqueio é inferior a 25 horas.';
                    }
                } elseif ($type === 'protect' && $title !== '') {
                    $requestTime = self::requestTimestamp($section['text']);
                    if ($requestTime !== null) {
                        $data = self::wikipedia($endpoint, [
                            'action' => 'query',
                            'list' => 'logevents',
                            'letype' => 'protect',
                            'leprop' => 'ids|title|user|timestamp|details',
                            'letitle' => $title,
                            'lelimit' => 1,
                            'format' => 'json',
                            'formatversion' => 2,
                        ]);
                        $protection = $data['query']['logevents'][0] ?? null;
                        if (
                            $protection !== null
                            && isset($protection['params']['description'])
                            && strtotime($protection['timestamp']) > $requestTime
                        ) {
                            $eligible = true;
                            $reason = 'A página foi protegida depois da solicitação; o bot fecharia o pedido.';
                        } else {
                            $reason = 'Não há evento de proteção posterior à solicitação.';
                        }
                    } else {
                        $reason = 'Não foi possível interpretar a data da solicitação para verificar o evento de proteção.';
                    }
                }
                if ($eligible) {
                    $closableCount++;
                }
                $items[] = [
                    'article' => $title !== '' ? $title : $page,
                    'status' => $eligible ? 'pending' : 'success',
                    'reason' => $reason,
                    'details' => ['pagina_de_pedidos' => $page],
                ];
            }
        }

        return self::result('blockrequest', 'Pedidos de bloqueio e proteção', [
            'pedidos_abertos_analisados' => $openCount,
            'pedidos_que_o_bot_fechariam' => $closableCount,
            'limite_por_pagina' => 10,
        ], $items);
    }

    private static function diagnoseBlockreverts(): array
    {
        $endpoint = 'https://pt.wikipedia.org/w/api.php';
        $rollbacks = self::wikipedia($endpoint, [
            'action' => 'query',
            'list' => 'recentchanges',
            'rctag' => 'mw-rollback',
            'rcprop' => 'title|user|ids|comment|tags',
            'rclimit' => 'max',
            'rcend' => gmdate('Y-m-d\\TH:i:s.000\\Z', strtotime('-30 minutes')),
            'format' => 'json',
            'formatversion' => 2,
        ]);
        $candidateTargets = [];
        foreach ($rollbacks['query']['recentchanges'] ?? [] as $rollback) {
            if (
                preg_match('/(?:Foi \[\[WP:REV\|revertida\]\] a edição|Foram \[\[WP:REV\|revertidas\]\] as edições) de \[\[Special:Contrib(?:s|uições|utions)\/\K[^\]\|]*/', $rollback['comment'] ?? '', $match)
                && $match[0] !== ($rollback['user'] ?? '')
            ) {
                $candidateTargets[] = $match[0];
            }
        }
        $eligibleUsers = [];
        foreach (array_chunk(array_values(array_unique($candidateTargets)), 10) as $chunk) {
            $users = self::wikipedia($endpoint, [
                'action' => 'query',
                'list' => 'users',
                'usprop' => 'groups',
                'ususers' => implode('|', $chunk),
                'format' => 'json',
                'formatversion' => 2,
            ]);
            foreach ($users['query']['users'] ?? [] as $user) {
                if (array_intersect(['autoreviewer', 'bureaucrat', 'eliminator', 'sysop'], $user['groups'] ?? []) !== []) {
                    $eligibleUsers[$user['name']] = true;
                }
            }
        }
        $done = preg_split('/\R/', self::getWikiText($endpoint, 'Usuário(a):BloqBot/revd'));
        $done = array_fill_keys(array_map('trim', $done), true);
        $items = [];
        foreach ($rollbacks['query']['recentchanges'] ?? [] as $rollback) {
            if (!preg_match('/(?:Foi \[\[WP:REV\|revertida\]\] a edição|Foram \[\[WP:REV\|revertidas\]\] as edições) de \[\[Special:Contrib(?:s|uições|utions)\/\K[^\]\|]*/', $rollback['comment'] ?? '', $match)) {
                continue;
            }
            $target = $match[0];
            if ($target === ($rollback['user'] ?? '') || !isset($eligibleUsers[$target])) {
                continue;
            }
            $revid = (string)($rollback['revid'] ?? '');
            $alreadyReported = isset($done[$revid]);
            $items[] = [
                'article' => $rollback['title'] ?? '(página não identificada)',
                'status' => $alreadyReported ? 'success' : 'pending',
                'reason' => $alreadyReported
                    ? "Reversão do autorrevisor {$target}, já registrada."
                    : "Reversão do autorrevisor {$target} por {$rollback['user']}; o bot registraria e notificaria o caso.",
                'details' => ['revisao' => $revid, 'reversor' => $rollback['user'] ?? ''],
            ];
        }

        return self::result('blockreverts', 'Reversões anteriores ao limite de 30 minutos', [
            'reversoes_analisadas' => count($rollbacks['query']['recentchanges'] ?? []),
            'candidatos_encontrados' => count($items),
            'corte_minutos' => 30,
            'limite_de_reversoes_da_api' => 10,
        ], $items);
    }

    private static function diagnoseBlockrollback(): array
    {
        $endpoint = 'https://pt.wikipedia.org/w/api.php';
        $logs = self::wikipedia($endpoint, [
            'action' => 'query',
            'list' => 'logevents',
            'leprop' => 'userid|details|ids|title|user|type|timestamp',
            'letype' => 'block',
            'lelimit' => 'max',
            'ledir' => 'older',
            'leend' => gmdate('Y-m-d\\TH:i:s\\Z', strtotime('-180 minutes')),
            'format' => 'json',
            'formatversion' => 2,
        ]);
        $events = $logs['query']['logevents'] ?? [];
        $rollbackerNames = [];
        foreach ($events as $event) {
            if (isset($event['user'])) {
                $rollbackerNames[] = $event['user'];
            }
        }
        $rollbackers = [];
        foreach (array_chunk(array_values(array_unique($rollbackerNames)), 10) as $chunk) {
            $data = self::wikipedia($endpoint, [
                'action' => 'query',
                'list' => 'users',
                'usprop' => 'groups',
                'ususers' => implode('|', $chunk),
                'format' => 'json',
                'formatversion' => 2,
            ]);
            foreach ($data['query']['users'] ?? [] as $user) {
                if (in_array('rollbacker', $user['groups'] ?? [], true)) {
                    $rollbackers[$user['name']] = true;
                }
            }
        }
        $names = [];
        foreach ($events as $event) {
            $target = explode(':', $event['title'] ?? '', 2)[1] ?? '';
            if ($target !== '') {
                $names[] = $target;
            }
        }
        $userRights = [];
        foreach (array_chunk(array_values(array_unique($names)), 50) as $chunk) {
            $data = self::wikipedia($endpoint, [
                'action' => 'query',
                'list' => 'users',
                'usprop' => 'rights',
                'ususers' => implode('|', $chunk),
                'format' => 'json',
                'formatversion' => 2,
            ]);
            foreach ($data['query']['users'] ?? [] as $user) {
                $userRights[$user['name']] = $user['rights'] ?? [];
            }
        }
        $notified = array_fill_keys(
            array_map('trim', preg_split('/\R/', self::getWikiText($endpoint, 'Usuário:BloqBot/rev'))),
            true
        );
        $items = [];
        foreach ($events as $event) {
            if (!isset($rollbackers[$event['user'] ?? ''])) {
                continue;
            }
            $target = explode(':', $event['title'] ?? '', 2)[1] ?? '';
            if ($target === '' || in_array('editsemiprotected', $userRights[$target] ?? [], true)) {
                continue;
            }
            if (($event['action'] ?? '') === 'unblock') {
                continue;
            }
            $expiry = $event['params']['expiry'] ?? null;
            $duration = $expiry === null || $expiry === 'infinity'
                ? PHP_INT_MAX
                : strtotime($expiry) - strtotime($event['timestamp']);
            if ($duration <= 86401) {
                continue;
            }
            $logId = (string)$event['logid'];
            $alreadyReported = isset($notified[$logId]);
            $items[] = [
                'article' => $target,
                'status' => $alreadyReported ? 'success' : 'pending',
                'reason' => $alreadyReported
                    ? "Bloqueio inadequado por {$event['user']}, já notificado."
                    : "Reversor {$event['user']} bloqueou uma conta não autoconfirmada por mais de 24 horas; o bot notificaria o incidente.",
                'details' => ['log' => $logId, 'expiracao' => $expiry ?? 'infinito'],
            ];
        }

        return self::result('blockrollback', 'Bloqueios anteriores ao limite de três horas', [
            'registros_analisados' => count($events),
            'incidentes_candidatos' => count($items),
            'corte_minutos' => 180,
            'limite_de_registros' => 10,
        ], $items);
    }

    private static function diagnoseEditnoticesbot(): array
    {
        $endpoint = 'https://pt.wikipedia.org/w/api.php';
        $variations = [
            'br' => [
                'escrito' => 'Categoria:!Artigos escritos em português brasileiro',
                'afinidade' => 'Categoria:!Artigos que mantêm fortes afinidades com o Brasil',
                'afluir' => 'MediaWiki:Editnotice-0-Brasil',
            ],
            'pt' => [
                'escrito' => 'Categoria:!Artigos escritos em português europeu',
                'afinidade' => 'Categoria:!Artigos com fortes afinidades a Portugal',
                'afluir' => 'MediaWiki:Editnotice-0-Portugal',
            ],
            'mz' => [
                'escrito' => 'Categoria:!Artigos escritos em português moçambicano',
                'afinidade' => 'Categoria:!Artigos com fortes afinidades a Moçambique',
                'afluir' => 'MediaWiki:Editnotice-0-Moçambique',
            ],
            'ao' => [
                'escrito' => 'Categoria:!Artigos escritos em português angolano',
                'afinidade' => 'Categoria:!Artigos com fortes afinidades a Angola',
                'afluir' => 'MediaWiki:Editnotice-0-Angola',
            ],
        ];
        $items = [];
        $createCount = 0;
        $deleteCount = 0;
        foreach ($variations as $code => $data) {
            $needed = [];
            foreach ([$data['afinidade'], $data['escrito']] as $category) {
                foreach (self::getCategoryMembers($endpoint, $category, 20, 1) as $member) {
                    $needed[self::editNoticePageKey($member['title'])] = true;
                }
            }
            $existing = self::getEmbeddedIn($endpoint, $data['afluir'], 50);
            $existing[self::editNoticePageKey($data['afluir'])] = true;
            $toCreate = array_diff_key($needed, $existing);
            $toDelete = array_diff_key($existing, $needed);
            $createCount += count($toCreate);
            $deleteCount += count($toDelete);
            foreach (array_slice(array_keys($toCreate), 0, 20) as $pageKey) {
                $items[] = [
                    'article' => "MediaWiki:Editnotice-0-{$pageKey}",
                    'status' => 'pending',
                    'reason' => "A variação {$code} requer a criação deste aviso.",
                ];
            }
            foreach (array_slice(array_keys($toDelete), 0, 20) as $pageKey) {
                $items[] = [
                    'article' => "MediaWiki:Editnotice-0-{$pageKey}",
                    'status' => 'pending',
                    'reason' => "A variação {$code} não requer mais este aviso; o bot o eliminaria.",
                ];
            }
        }

        return self::result('editnoticesbot', 'Avisos de edição para variantes do português', [
            'avisos_a_criar' => $createCount,
            'avisos_a_eliminar' => $deleteCount,
            'limite_de_membros_por_categoria' => 20,
            'limite_de_avisos_existentes_por_variante' => 50,
            'itens_exibidos_por_tipo_e_variacao' => 20,
        ], $items);
    }

    private static function diagnoseFnc(): array
    {
        $endpoint = 'https://pt.wikipedia.org/w/api.php';
        $params = [
            'action' => 'query',
            'list' => 'allpages',
            'apprefix' => 'Fontes confiáveis/Central de confiabilidade/',
            'apnamespace' => 4,
            'apfilterredir' => 'nonredirects',
            'aplimit' => 'max',
            'format' => 'json',
            'formatversion' => 2,
        ];
        $sources = [];
        do {
            $data = self::wikipedia($endpoint, $params);
            foreach ($data['query']['allpages'] ?? [] as $page) {
                if (!in_array((int)($page['pageid'] ?? 0), [6839845, 6839835], true)) {
                    $sources[$page['title']] = true;
                }
            }
            $params['apcontinue'] = $data['continue']['apcontinue'] ?? null;
        } while ($params['apcontinue'] !== null);
        $rejected = self::getCategoryMembers($endpoint, 'Categoria:!Propostas de fontes não confiáveis rejeitadas', 100);
        foreach ($rejected as $page) {
            unset($sources[$page['title']]);
        }

        $items = [];
        $incomplete = count($sources) > 25;
        foreach (array_slice(array_keys($sources), 0, 25) as $source) {
            $parse = self::wikipedia($endpoint, [
                'action' => 'parse',
                'page' => $source,
                'prop' => 'wikitext',
                'format' => 'json',
                'formatversion' => 2,
            ]);
            $text = $parse['parse']['wikitext'] ?? '';
            preg_match_all('/^(==)[ \t]*(.+?)[ \t]*\1[ \t]*$/m', $text, $headings, PREG_OFFSET_CAPTURE);
            $consensus = 'Não foi possível localizar uma seção de consenso.';
            for ($index = count($headings[0]) - 1; $index >= 0; $index--) {
                $start = $headings[0][$index][1];
                $nextIndex = $index + 1;
                $end = $headings[0][$nextIndex][1] ?? strlen($text);
                $section = substr($text, $start, $end - $start);
                if (preg_match('/\| *estado *= *([^\|\n]+)/i', $section, $state)) {
                    $stateValue = trim($state[1]);
                    if ($stateValue === 'inconclusivo') {
                        continue;
                    }
                    $consensus = "Último estado conclusivo: {$stateValue}.";
                } else {
                    $consensus = 'A última seção não informa estado; o bot a considera conclusiva.';
                }
                break;
            }
            $items[] = [
                'article' => $source,
                'status' => 'pending',
                'reason' => $consensus,
            ];
        }

        return self::result('fnc', 'Wikipédia:Fontes não confiáveis/Lista', [
            'propostas_na_categoria_de_rejeitadas' => count($rejected),
            'fontes_aprovadas_ou_em_analise' => count($sources),
            'fontes_detalhadas' => count($items),
            'limite_de_detalhamento' => 25,
            'limite_de_propostas_rejeitadas' => 100,
            'observacao' => $incomplete ? 'A listagem de estados foi limitada às primeiras 25 fontes.' : 'Foram examinadas todas as fontes retornadas.',
        ], $items);
    }

    private static function diagnoseCleanupusercategories(): array
    {
        if (!extension_loaded('mysqli') || !function_exists('posix_getpwuid')) {
            throw new RuntimeException('Este ambiente não disponibiliza mysqli ou posix para consultar a réplica do Toolforge.');
        }
        $user = posix_getpwuid(posix_getuid());
        $credentialsPath = $user['dir'] . DIRECTORY_SEPARATOR . 'replica.my.cnf';
        if (!is_file($credentialsPath)) {
            throw new RuntimeException('O arquivo privado replica.my.cnf não está disponível para consultar as categorias.');
        }
        $credentials = parse_ini_file($credentialsPath);
        if (!is_array($credentials) || empty($credentials['user']) || !isset($credentials['password'])) {
            throw new RuntimeException('Não foi possível ler as credenciais privadas da réplica.');
        }
        $mysqli = new mysqli(
            'ptwiki.analytics.db.svc.wikimedia.cloud',
            $credentials['user'],
            $credentials['password'],
            'ptwiki_p'
        );
        unset($credentials, $user);
        if ($mysqli->connect_errno) {
            throw new RuntimeException('Falha ao conectar à réplica do Toolforge: ' . $mysqli->connect_error);
        }
        $mysqli->set_charset('utf8mb4');
        $sql = "SELECT lt_title, COUNT(*) AS page_count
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
            ORDER BY page_count DESC
            LIMIT 25";
        $query = $mysqli->query($sql);
        if ($query === false) {
            $error = $mysqli->error;
            $mysqli->close();
            throw new RuntimeException('A consulta de categorias falhou: ' . $error);
        }
        $items = [];
        $categoryCount = 0;
        while ($row = $query->fetch_assoc()) {
            $categoryCount++;
            $members = self::getCategoryMembers(
                'https://pt.wikipedia.org/w/api.php',
                'Categoria:' . str_replace('_', ' ', $row['lt_title']),
                5,
                2
            );
            foreach ($members as $member) {
                if (preg_match('/\.(?:js|css)$/i', $member['title'])) {
                    continue;
                }
                $items[] = [
                    'article' => $member['title'],
                    'status' => 'pending',
                    'reason' => 'A página está em uma categoria de artigos; o bot verificaria se o vínculo está no texto ou é transcluído.',
                    'details' => ['categoria' => $row['lt_title']],
                ];
                if (count($items) >= 50) {
                    break 2;
                }
            }
        }
        $query->free();
        $mysqli->close();

        return self::result('cleanupusercategories', 'Categorias de artigos em páginas de usuário', [
            'categorias_consultadas_na_replicacao' => $categoryCount,
            'amostras_de_paginas' => count($items),
            'limite_de_categorias' => 25,
            'limite_de_paginas' => 50,
        ], $items);
    }

    private static function getEmbeddedIn(string $endpoint, string $title, int $limit): array
    {
        $pages = [];
        $params = [
            'action' => 'query',
            'list' => 'embeddedin',
            'eititle' => $title,
            'einamespace' => 8,
            'eilimit' => min($limit, 10),
            'format' => 'json',
            'formatversion' => 2,
        ];
        do {
            $data = self::wikipedia($endpoint, $params);
            foreach ($data['query']['embeddedin'] ?? [] as $page) {
                $pages[self::editNoticePageKey($page['title'])] = true;
                if (count($pages) >= $limit) {
                    break 2;
                }
            }
            $params['eicontinue'] = $data['continue']['eicontinue'] ?? null;
        } while ($params['eicontinue'] !== null);

        return $pages;
    }

    private static function editNoticePageKey(string $title): string
    {
        $title = str_replace(['MediaWiki:Editnotice-0-', 'Discussão:'], '', $title);
        return str_replace('/', '-', $title);
    }

    private static function splitSections(string $wikitext): array
    {
        preg_match_all('/^(={2,6})[ \t]*(.+?)[ \t]*\1[ \t]*$/m', $wikitext, $headings, PREG_OFFSET_CAPTURE);
        $sections = [[
            'title' => '',
            'text' => substr($wikitext, 0, $headings[0][0][1] ?? strlen($wikitext)),
        ]];
        foreach ($headings[0] as $index => $heading) {
            $start = $heading[1] + strlen($heading[0]);
            $end = isset($headings[0][$index + 1])
                ? $headings[0][$index + 1][1]
                : strlen($wikitext);
            $sections[] = [
                'title' => $headings[2][$index][0],
                'text' => substr($wikitext, $start, $end - $start),
            ];
        }

        return $sections;
    }

    private static function requestTimestamp(string $text): ?int
    {
        if (!preg_match('/(\d{1,2})h(\d{1,2})min de (\d{1,2}) de ([^ ]+) de (\d{1,4}) \(UTC\)/', $text, $match)) {
            return null;
        }
        $months = [
            'janeiro' => '01', 'fevereiro' => '02', 'março' => '03', 'abril' => '04',
            'maio' => '05', 'junho' => '06', 'julho' => '07', 'agosto' => '08',
            'setembro' => '09', 'outubro' => '10', 'novembro' => '11', 'dezembro' => '12',
        ];
        if (!isset($months[$match[4]])) {
            return null;
        }
        $timestamp = strtotime(sprintf(
            '%04d-%s-%02dT%02d:%02d:00Z',
            (int)$match[5],
            $months[$match[4]],
            (int)$match[3],
            (int)$match[1],
            (int)$match[2]
        ));

        return $timestamp === false ? null : $timestamp;
    }

    private static function parseProposals(string $wikitext): array
    {
        preg_match_all(
            '/^(={2,6})[ \t]*(.+?)[ \t]*\1[ \t]*$/m',
            $wikitext,
            $headings,
            PREG_OFFSET_CAPTURE
        );

        $proposals = [];
        $headingCount = count($headings[0]);
        for ($index = 0; $index < $headingCount; $index++) {
            $contentStart = $headings[0][$index][1] + strlen($headings[0][$index][0]);
            $contentEnd = $index + 1 < $headingCount
                ? $headings[0][$index + 1][1]
                : strlen($wikitext);
            $section = substr($wikitext, $contentStart, $contentEnd - $contentStart);
            $proposals[] = self::analyzeProposal(trim($headings[2][$index][0]), $section);
        }

        return $proposals;
    }

    private static function analyzeProposal(string $heading, string $section): array
    {
        $section = preg_replace('/ *<!--(.*?)-->/', '', $section);
        $fields = [];
        foreach ([
            'timestamp' => '/\| *timestamp *= *(\d+)/',
            'bot' => '/\| *bot *= *(\w)/',
            'article' => '/\| *artigo *= *([^\n<]*)/',
        ] as $key => $pattern) {
            if (preg_match($pattern, $section, $matches)) {
                $fields[$key] = trim($matches[1]);
            }
        }

        preg_match_all('/{{[Cc]oncordo}}/', $section, $approvals);
        preg_match_all('/{{[Dd]iscordo}}/', $section, $rejections);
        $approvalCount = count($approvals[0]);
        $rejectionCount = count($rejections[0]);
        $article = $fields['article'] ?? $heading;
        if (!isset($fields['timestamp'], $fields['bot'], $fields['article'])) {
            return [
                'heading' => $heading,
                'article' => $article,
                'status' => 'invalid',
                'reason' => 'A seção não contém todos os campos necessários para analisar a proposta.',
                'approvals' => $approvalCount,
                'rejections' => $rejectionCount,
                'elapsed_hours' => null,
                'required_approvals' => null,
            ];
        }

        if ($fields['bot'] !== 's') {
            return [
                'heading' => $heading,
                'article' => $article,
                'status' => 'not_pending',
                'reason' => "A proposta não está marcada como pendente (bot={$fields['bot']}).",
                'approvals' => $approvalCount,
                'rejections' => $rejectionCount,
                'elapsed_hours' => max(0, (time() - (int)$fields['timestamp']) / 3600),
                'required_approvals' => null,
            ];
        }

        $elapsedSeconds = time() - (int)$fields['timestamp'];
        $analysis = ProposalAnalyzer::analyze([
            'bot' => $fields['bot'],
            'concordo' => $approvalCount,
            'discordo' => $rejectionCount,
            'elapsed' => $elapsedSeconds,
        ]);
        $status = [
            'SKIP' => $fields['bot'] === 's' ? 'pending' : 'not_pending',
            'APPROVED' => 'approved',
            'REJECTED' => 'rejected',
        ][$analysis['status']];
        return self::proposalResult(
            $heading,
            $article,
            $status,
            $analysis['reason'],
            $approvalCount,
            $rejectionCount,
            max(0, $elapsedSeconds / 3600),
            $analysis['required_approvals']
        );
    }

    private static function proposalResult(
        string $heading,
        string $article,
        string $status,
        string $reason,
        int $approvals,
        int $rejections,
        float $elapsedHours,
        int $requiredApprovals
    ): array {
        return [
            'heading' => $heading,
            'article' => $article,
            'status' => $status,
            'reason' => $reason,
            'approvals' => $approvals,
            'rejections' => $rejections,
            'elapsed_hours' => $elapsedHours,
            'required_approvals' => $requiredApprovals,
        ];
    }
}
