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
        } else {
            $renameDeadline = date("U", strtotime($timestamp)) + 432000;
            if ($renameDeadline < time()) {
                $this->nullEdit($userTalk);
            }
        }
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
        } else {
            if ($this->isPendingRequest($userTalk)) {
                return '';
            } else {
                $user = $this->getUserFromUserTalk($userTalk);
                return "\n\n{{subst:Nome de usuário impróprio/BloqBot|{$user}}}";
            }
        }
    }

    /**
     * Processa usuários notificados
     */
    private function processNotifiedUsers() {
        $cat = "Categoria:!Usuários_com_nomes_impróprios_notificados";
        $notified = $this->getCategorizedUserTalkPages($cat);
        foreach ($notified as $user) {
            echo "Processando usuário {$user["title"]}\n";
            $this->checkAndRemoveCategory($user["title"], $user["timestamp"]);
        }
    }

    /**
     * Processa usuários passíveis de bloqueio
     */
    private function processPendingUsers() {
        $cat = "Categoria:!Usuários_com_nomes_impróprios_passíveis_de_bloqueio";
        $pending = $this->getCategorizedUserTalkPages($cat);

        $requests = '';
        foreach ($pending as $user) {
        	echo "Processando usuário {$user["title"]}\n";
            $requests .= $this->checkAndPrepareRequest($user["title"], $user["timestamp"]);
        }
        $this->edit(
            $requests,
            "append",
            false,
            "bot: Inserindo pedido(s) de usuário(s) notificado(s) há 5 dias",
            "Wikipédia:Pedidos/Revisão de nomes de usuário"
        );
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

        foreach ($log as $event) {
            #Verifica se o usuário renomeado está bloqueado localmente
            $username = $event["params"]["newuser"] ?? null;
            if ($username === null) {
                continue;
            }

            if ($this->isUserBlocked("User talk:{$username}")) {
                echo "Processando usuário {$username}\n";
                #Verifa se o usuário já está na categoria de monitoramento de usuários notificados
                if (array_search($username, $listUsers) === false) {
                    #Se não estiver, adiciona categoria de monitoramento de usuários notificados
                    echo "- Usuário {$username} não está na categoria de monitoramento de usuários renomeados, adicionando...\n";
                    $this->edit(
                        "\n{{subst:Nome de usuário impróprio/Renomeado|{$username}}}",
                        "append",
                        true,
                        "bot: Inserindo categoria de usuário renomeado",
                        "User talk:{$username}"
                    );
                }
            }
        }
    }

    /**
     * Processa usuários
     */
    public function processUsers() {
        $this->processNotifiedUsers();
        $this->processPendingUsers();
        $this->processRenamedUsers();
    }

}

//Executa script
$badNames = new BadNames('https://pt.wikipedia.org/w/api.php', $usernameBQ, $passwordBQ);
$badNames->processUsers();