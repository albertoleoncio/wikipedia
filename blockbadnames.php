<?php
require_once __DIR__ . '/bin/cli-guard.php';
require_once './bin/globals.php';
require_once 'WikiAphpi/main.php';
date_default_timezone_set('UTC');

/**
 *
 */
class BadNames extends WikiAphpiLogged {

    /**
     * Remove marcação de categoria de usuários notificados
     * @param sting $userTalk Página de discussão do usuário
     * @return int Revision number
     */
    private function removeImproperNameCategory($userTalk) {
        $html = preg_replace(
            '/{{#ifeq:[^\|]*\|{{PAGENAME}}\|{{#ifexpr:.*\]\]}}}}/',
            '',
            $this->get($userTalk)
        );
        return $this->edit(
            $html,
            null,
            true,
            "bot: Removendo categoria de nome impróprio",
            $userTalk
        );
    }

    /**
     * Recupera usuários listados na categoria de monitoramento
     * @param sting $categoryTitle Nome da categoria
     * @return array Lista de páginas de discussão destes usuários
     */
    private function getCategorizedUserTalkPages($categoryTitle) {
        $params = [
            "action"  => "query",
            "format"  => "php",
            "list"    => "categorymembers",
            "cmtitle" => $categoryTitle,
            "cmprop"  => "title|timestamp",
            "cmsort"  => "timestamp",
            "cmlimit" => "max"
        ];
        return $this->see($params)["query"]["categorymembers"];
    }

    /**
     * Recupera nome de usuário pela sua página de discussão
     * @param string $userTalk Página de discussão do usuário
     * @return string Nome do usuário
     */
    private function getUserFromUserTalk($userTalk) {
        return preg_replace('/.*?:/', '', $userTalk);
    }

    /**
     * Verifica se há bloqueios ativos para o usuário informado
     * @param string $userTalk Página de discussão do usuário
     * @return bool True if blocked, false if is not
     */
    private function isUserBlocked($userTalk) {
        $params = [
            "action"  => "query",
            "format"  => "php",
            "list"    => "blocks",
            "bkusers" => $this->getUserFromUserTalk($userTalk)
        ];

        //Executa API
        $api = $this->see($params);

        //Coleta subarray com bloqueios
        $info = $api['query']['blocks'] ?? false;
        if ($info === false) {
            throw new ContentRetrievalException($api);
        }

        //Verifica se há bloqueio ativo
        if (isset($info['0'])) {
            return true;
        } else {
            return false;
        }

    }

    /**
     * Recupera lista de eventos de log de renomeação de usuários
     * @param string $logType Tipo de log
     * @param int $limit Quantidade de eventos a serem recuperados
     * @return array Lista de eventos
     */
    private function getRenameLog() {
        $params = [
            "action"  => "query",
            "list"    => "logevents",
            "formatversion" => "2",
            "letype"  => "renameuser",
            "lelimit" => "50",
        ];
        return $this->see($params)["query"]["logevents"];
    }

    /**
     * Coleta lista de afluentes da página de discussão do usuário
     * @param string $userTalk Página de discussão do usuário
     * @return array Lista de páginas afluentes
     */
    private function getLinkshere($userTalk) {
        $params = [
            "action"  => "query",
            "format"  => "php",
            "prop"    => "linkshere",
            "titles"  => $userTalk
        ];
        $result = end($this->see($params)["query"]["pages"]);
        return $result["linkshere"] ?? array();
    }

    /**
     * Executa edição nula em página para que as categorias sejam reiniciadas
     * @param string $userTalk Página de discussão do usuário
     * @return int Revision number
     */
    private function nullEdit($userTalk) {
        return $this->edit(
            "\n\n",
            "append",
            true,
            "bot: Null edit",
            $userTalk
        );
    }

    /**
     * Verifica se usuário possui pedido pendente de renomeação ou bloqueio
     * @param string $userTalk Página de discussão do usuário
     * @return bool Verdadeiro caso exista pedido, falso caso contrário
     */
    private function isPendingRequest($userTalk) {
        $linkshere = $this->getLinkshere($userTalk);
        if (array_search("6286011", array_column($linkshere, 'pageid')) !== false) {
            return true;
        }
        return false;
    }

    /**
     * Verifica se usuário notificado ainda não está bloqueado.
     * Caso não esteja, faz um null edit para recarregar categorias.
     * Caso contrário, remove categoria de monitoramento
     * @param string $userTalk Página de discussão do usuário
     * @param int $timestamp Horário de categorização
     */
    private function checkAndRemoveCategory($userTalk, $timestamp) {
        if ($this->isUserBlocked($userTalk)) {
            $this->removeImproperNameCategory($userTalk);
            return 'category_removed';
        } else {
            $renameDeadline = date("U", strtotime($timestamp)) + 432000;
            if ($renameDeadline < time()) {
                $this->nullEdit($userTalk);
                return 'categories_refreshed';
            }
        }

        return 'unchanged';
    }

    /**
     * Verifica se usuário pendente ainda não está bloqueado
     * Caso esteja, remove categorias de monitoramento
     * Caso contrário, verifica se há pedidos em espera
     * Se não houver, retorna código para notificar
     * @param type $userTalk Página de discussão do usuário
     * @return type
     */
    private function checkAndPrepareRequest($userTalk) {
        if ($this->isUserBlocked($userTalk)) {
            $this->removeImproperNameCategory($userTalk);
            return ['', true];
        } else {
            if ($this->isPendingRequest($userTalk)) {
                return ['', false];
            } else {
                $user = $this->getUserFromUserTalk($userTalk);
                return ["\n\n{{subst:Nome de usuário impróprio/BloqBot|{$user}}}", false];
            }
        }
    }

    /**
     * Processa usuários notificados
     */
    private function processNotifiedUsers() {
        $cat = "Categoria:!Usuários_com_nomes_impróprios_notificados";
        $notified = $this->getCategorizedUserTalkPages($cat);
        $stats = ['checked' => count($notified), 'categories_removed' => 0, 'categories_refreshed' => 0];
        foreach ($notified as $user) {
            $result = $this->checkAndRemoveCategory($user["title"], $user["timestamp"]);
            if ($result === 'category_removed') {
                $stats['categories_removed']++;
            } elseif ($result === 'categories_refreshed') {
                $stats['categories_refreshed']++;
            }
        }

        return $stats;
    }

    /**
     * Processa usuários passíveis de bloqueio
     */
    private function processPendingUsers() {
        $cat = "Categoria:!Usuários_com_nomes_impróprios_passíveis_de_bloqueio";
        $pending = $this->getCategorizedUserTalkPages($cat);

        $requests = '';
        $categoriesRemoved = 0;
        foreach ($pending as $user) {
            list($request, $categoryRemoved) = $this->checkAndPrepareRequest($user["title"], $user["timestamp"]);
            $requests .= $request;
            $categoriesRemoved += (int)$categoryRemoved;
        }
        $this->edit(
            $requests,
            "append",
            false,
            "bot: Inserindo pedido(s) de usuário(s) notificado(s) há 5 dias",
            "Wikipédia:Pedidos/Revisão de nomes de usuário"
        );

        return [
            'checked' => count($pending),
            'requests_added' => substr_count($requests, '{{subst:Nome de usuário impróprio/BloqBot|'),
            'categories_removed' => $categoriesRemoved,
        ];
    }

    /**
     * Processa usuários renomeados
     */
    private function processRenamedUsers() {
        $log = $this->getRenameLog();
        $alreadyCategorized = $this->getCategorizedUserTalkPages("Categoria:!Usuários_renomeados_aguardando_nova_análise");
        $listUsers = [];
        foreach ($alreadyCategorized as $user) {
            $listUsers[] = $this->getUserFromUserTalk($user["title"]);
        }

        $added = 0;
        foreach ($log as $event) {
            #Verifica se o usuário renomeado está bloqueado localmente
            $username = $event["params"]["newuser"] ?? null;
            if ($username === null) {
                continue;
            }

            if ($this->isUserBlocked("User talk:{$username}")) {
                #Verifa se o usuário já está na categoria de monitoramento de usuários notificados
                if (array_search($username, $listUsers) === false) {
                    #Se não estiver, adiciona categoria de monitoramento de usuários notificados
                    $this->edit(
                        "\n{{subst:Nome de usuário impróprio/Renomeado|{$username}}}",
                        "append",
                        true,
                        "bot: Inserindo categoria de usuário renomeado",
                        "User talk:{$username}"
                    );
                    $added++;
                }
            }
        }

        return ['rename_events' => count($log), 'monitoring_categories_added' => $added];
    }

    /**
     * Processa usuários
     */
    public function processUsers() {
        return [
            'notified' => $this->processNotifiedUsers(),
            'pending' => $this->processPendingUsers(),
            'renamed' => $this->processRenamedUsers(),
        ];
    }

}

//Executa script
$badNames = new BadNames('https://pt.wikipedia.org/w/api.php', $usernameBQ, $passwordBQ);
$report = $badNames->processUsers();
printf(
    "Resumo: notificadas_verificadas=%d; categorias_removidas=%d; categorias_atualizadas=%d; pedidos_verificados=%d; pedidos_criados=%d; eventos_renomeacao=%d; novas_marcacoes=%d\n",
    $report['notified']['checked'],
    $report['notified']['categories_removed'] + $report['pending']['categories_removed'],
    $report['notified']['categories_refreshed'],
    $report['pending']['checked'],
    $report['pending']['requests_added'],
    $report['renamed']['rename_events'],
    $report['renamed']['monitoring_categories_added']
);