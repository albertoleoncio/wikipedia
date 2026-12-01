<?php
require_once './bin/globals.php';
require_once 'WikiAphpi/main.php';

/**
 * Class BlockingDiscussion
 * This class represents a Wikipedia discussion about blocking a user.
 */
class BlockingDiscussion extends WikiAphpiOAuth
{
    private $captchaSubmission = [];
    private $lastApiResponse = [];

    /**
     * Attach CAPTCHA data only to the API edit request made for the current workflow step.
     */
    public function setCaptchaSubmission(array $captchaSubmission)
    {
        $this->captchaSubmission = $captchaSubmission;
    }

    public function performRequest(array $params, bool $isPost, array $headers = []): array
    {
        if ($isPost && ($params['action'] ?? null) === 'edit') {
            $params += $this->captchaSubmission;
        }

        $this->lastApiResponse = parent::performRequest($params, $isPost, $headers);
        return $this->lastApiResponse;
    }

    /**
     * Retrieve the category data for a given account name.
     *
     * @param string $conta The account name to retrieve the category data for.
     *
     * @return array The category data.
     */
    private function getCategory($conta)
    {
        $params = [
            "action"    => "query",
            "format"    => "php",
            "prop"      => "categories",
            "titles"    => "Wikipédia:Pedidos a administradores/Discussão de bloqueio/$conta"
        ];
        $data = $this->see($params);
        return $data['query']["pages"];
    }

    /**
     * Retrieve the count of prefix search data for a given account name.
     *
     * @param string $conta The account name to retrieve the prefix search data count for.
     *
     * @return string The count of prefix search data plus one.
     */
    private function getCount($conta)
    {
        $params = [
          "action"   => "query",
          "list"     => "prefixsearch",
          "pslimit"  => "max",
          "pssearch" => "Wikipédia:Pedidos a administradores/Discussão de bloqueio/$conta/",
          "format"   => "php"
        ];
        $data = $this->see($params);
        $count = count($data['query']['prefixsearch']) + 1;
        return "/$count";
    }

    /**
     * Create a new discussion page for a given account name, defense statement, evidence,
     * diff of the defense statement and subpage (optional).
     *
     * @param string $conta The account name to generate the new discussion page for.
     * @param string $defesa The defense statement for the new discussion page.
     * @param string $evidence The evidence for the new discussion page.
     * @param string $diff The diff of the defense statement
     * @param string $subpage The optional subpage to generate the new discussion page for.
     *
     * @return int The revision number of the edit.
     */
    private function doNewDB($conta, $defesa, $evidence, $diff, $subpage = '')
    {
        $text  = "{{subst:DB2";
        $text .= "|";
        $text .= "1 = $evidence";
        $text .= "|";
        $text .= "2 = {{subst:#if:$defesa|{{citação2|1=$defesa|2={{subst:#if:$diff|{{dif|$diff}}}}}}}}";
        $text .= "|";
        $text .= "3 = {{subst:#if:$evidence|~~~~~}}";
        $text .= "|";
        $text .= "4 = {{subst:#if:$defesa|~~~~~}}";
        $text .= "}}";
        return $this->edit(
            $text, 
            NULL, 
            FALSE, 
            "Criando discussão de bloqueio{$subpage}", 
            "Wikipedia:Pedidos a administradores/Discussão de bloqueio/{$conta}{$subpage}"
        );
    }

    /**
     * Add a discussion page to the list of pending discussions on Wikipedia.
     *
     * @param string $conta The name of the account to add to the list.
     * @param string $subpage The subpage for the discussion (optional).
     *
     * @return int The revision number of the edit.
     */
    private function doAddList($conta, $subpage = '')
    {
        return $this->edit(
            "{{Ver discussão|Wikipédia:Pedidos a administradores/Discussão de bloqueio/{$conta}{$subpage}|l1=$conta}}", 
            'append', 
            FALSE, 
            "Publicando DB na lista de pedidos", 
            "Wikipédia:Pedidos a administradores/Discussão de bloqueio/Lista de pedidos"
        );
    }

    /**
     * Update the "MRConduta" template on Wikipedia with a new discussion.
     *
     * @param string $conta The name of the account being discussed.
     * @param string $subpage The subpage for the discussion (optional).
     *
     * @return int The revision number of the edit
     */
    private function doMRConduta($conta, $subpage = '')
    {
        $text = file_get_contents("https://pt.wikipedia.org/w/index.php?title=Template:MRConduta&action=raw");
        $text = preg_replace(
            '/BloqueioAbertosTotal=(\d)/',
            'BloqueioAbertosTotal={{subst:#expr:$1+1}}',
            $text
        );
        $text = str_replace(
            "|BloqueioConcluídosTotal",
            "* [[Wikipédia:Pedidos a administradores/Discussão de bloqueio/{$conta}{$subpage}|$conta]]\n|BloqueioConcluídosTotal",
            $text
        );
        return $this->edit(
            $text, 
            NULL, 
            FALSE, 
            "Publicando DB no painel de pedidos", 
            "Template:MRConduta"
        );
    }

    /**
     * Move the previous discussion page to a subpage.
     *
     * @param string $conta The username of the blocked user.
     * @return string The new page's title after renamed
     */
    private function doMoveOldDB($conta)
    {
        return $this->move(
            "Wikipedia:Pedidos a administradores/Discussão de bloqueio/$conta", 
            "Wikipédia:Pedidos a administradores/Discussão de bloqueio/$conta/1", 
            'Arquivando discussão anterior'
        );

    }

    /**
     * Create a new disambiguation page for the blocked user.
     *
     * @param string $conta The username of the blocked user.
     * @return int The revision ID of the edit
     */
    private function doDesambig($conta)
    {
        $text  = "{{!Desambiguação}}\n";
        $text .= "\n";
        $text .= "*[[/1|1.º pedido]]\n";
        $text .= "*[[/2|2.º pedido]]\n";
        $text .= "\n";
        $text .= "[[Categoria:!Desambiguações de $conta]]\n";
        $text .= "[[Categoria:!Desambiguações de pedidos de discussão de bloqueio|$conta]]";
        return $this->edit(
            $text, 
            NULL, 
            FALSE, 
            "Publicando página de desambiguação", 
            "Wikipedia:Pedidos a administradores/Discussão de bloqueio/$conta"
        );
    }


    /**
     * Request/send a mass message for an user's discussion block.
     *
     * @param string $conta The name of the blocked user.
     * @param bool $sysop A boolean indicating if the current user is a sysop or not.
     * @return int|array The revision ID of the edit (not sysop) or an array with the mass message API result.
     */
    private function doRequestMassMessage($conta, $sysop, $username)
    {
        $params = [
                'spamlist'  => 'Wikipédia:Pedidos/Discussão de bloqueio/Massmessage',
                'subject'   => "Discussão de bloqueio de $conta",
                'message'   => "{{subst:Usuário:Teles/MassMessage/Desbloqueio|1=$conta|2=$username|3=~~~~~}}"
        ];
        if ($sysop) {
            $params += [
                'action'    => 'massmessage',
                'token'     => $this->getCsrfToken(),
            ];
            return $this->do($params);
        } else {
            $params += [
                'title'     => 'Especial:Mensagens em massa'
            ];
            $link = 'https://pt.wikipedia.org/w/index.php?' . http_build_query($params);
            $text = file_get_contents("https://pt.wikipedia.org/w/index.php?title=Project:Pedidos/Outros/PreloadMassMessageDB&action=raw");
            $text = str_replace('$1', $conta, $text);
            $text = str_replace('$2',  $link, $text);
            $text = str_replace('<noinclude />', '', $text);
            return $this->edit(
                $text, 
                'new', 
                FALSE, 
                "Mensagens em massa para discussão de bloqueio do usuário $conta", 
                'Wikipédia:Pedidos/Outros'
            );
        }
    }

    /**
     * Notifying a user about their discussion block.
     *
     * @param string $conta The username of the user to notify.
     * @return array An array containing information about the link.
     */
    private function doNotifyUser($conta)
    {
        return $this->edit(
            '{{subst:Notificação de discussão de bloqueio|titulo=não}}', 
            'new', 
            FALSE, 
            "Notificação de discussão de bloqueio", 
            "User talk:$conta"
        );
    }

    /**
     * Check if a discussion page is a disambiguation page
     *
     * @param array $result The API result from querying the discussion page
     * @return bool True if the discussion page is a disambiguation page, false otherwise
     */
    private function isDesambig($result)
    {
        $categories = end($result)['categories'];
        foreach ($categories as $cat) {
            if ($cat['title'] === 'Categoria:!Desambiguações de pedidos de discussão de bloqueio') {
                return true;
            }
        }
        return false;
    }

    /**
     * Runs the script for a given user account, generating and returning the required actions to be taken as an array of strings.
     *
     * @param string $conta The name of the user account to generate the actions for.
     * @param string $evidence The evidence string to be used in the new discussion page.
     * @param string $defesa The defense string to be used in the new discussion page.
     * @param string $diff The diff string to be used in the new discussion page.
     * @param array $user Info about the user from OAuth.
     * @return void
    */
    public function createWorkflow($conta, $evidence, $defesa, $diff, $user)
    {
        // Check if the user are a sysop, which will allow them to mass message directly
        $sysop = in_array('massmessage', $user['rights']);

        // Get data from the discussion page, if it exists
        $result = $this->getCategory($conta);

        // Determine if this is the first discussion page for the user
        $isFirst = isset($result['-1']);

        // Determine if the discussion page is a disambiguation page
        $isDesambig = !$isFirst && $this->isDesambig($result);

        // Determine the index for the new discussion page based on whether it's the first or a disambiguation page
        $index = $isFirst ? '' : ($isDesambig ? $this->getCount($conta) : '/2');

        $steps = ['new-db', 'add-list', 'mr-conduta'];
        if (!$isFirst && !$isDesambig) {
            $steps[] = 'move-old-db';
            $steps[] = 'disambiguation';
        }
        $steps[] = 'mass-message';
        $steps[] = 'notify-user';

        return [
            'conta' => $conta,
            'evidence' => $evidence,
            'defesa' => $defesa,
            'diff' => $diff,
            'index' => $index,
            'sysop' => $sysop,
            'username' => $user['username'],
            'steps' => $steps,
            'current' => 0,
        ];
    }

    public function currentStepNeedsCaptcha(array $workflow)
    {
        $step = $workflow['steps'][$workflow['current']] ?? null;
        return $step !== null
            && $step !== 'move-old-db'
            && !($step === 'mass-message' && $workflow['sysop']);
    }

    public function runWorkflowStep(array $workflow, array $captchaSubmission)
    {
        $step = $workflow['steps'][$workflow['current']] ?? null;
        if ($step === null) {
            throw new LogicException('Não há uma etapa de edição pendente.');
        }

        $this->setCaptchaSubmission($captchaSubmission);
        try {
            switch ($step) {
                case 'new-db':
                    $this->doNewDB(
                        $workflow['conta'],
                        $workflow['defesa'],
                        $workflow['evidence'],
                        $workflow['diff'],
                        $workflow['index']
                    );
                    break;
                case 'add-list':
                    $this->doAddList($workflow['conta'], $workflow['index']);
                    break;
                case 'mr-conduta':
                    $this->doMRConduta($workflow['conta'], $workflow['index']);
                    break;
                case 'move-old-db':
                    $this->doMoveOldDB($workflow['conta']);
                    break;
                case 'disambiguation':
                    $this->doDesambig($workflow['conta']);
                    break;
                case 'mass-message':
                    $this->doRequestMassMessage(
                        $workflow['conta'],
                        $workflow['sysop'],
                        $workflow['username']
                    );
                    break;
                case 'notify-user':
                    $this->doNotifyUser($workflow['conta']);
                    break;
                default:
                    throw new LogicException('Etapa desconhecida no fluxo de edição.');
            }
        } finally {
            $this->setCaptchaSubmission([]);
        }
    }

    public function getCaptchaFailure()
    {
        return $this->lastApiResponse['edit']['captcha']
            ?? $this->lastApiResponse['error']['captcha']
            ?? null;
    }
}


/**
 * Handle the multi-edit workflow one API action at a time so each edit can carry
 * its own hCaptcha response token.
 */
$conta =    filter_input(INPUT_POST, 'conta',    FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$evidence = filter_input(INPUT_POST, 'evidence', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$defesa =   filter_input(INPUT_POST, 'defesa',   FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$diff =     filter_input(INPUT_POST, 'diff',     FILTER_SANITIZE_FULL_SPECIAL_CHARS);
$discussion = new BlockingDiscussion('https://pt.wikipedia.org/w/api.php', $db_consumer_token, $db_secret_token);
$user = $discussion->checkLogin();

session_start();
if (!isset($_SESSION['dbFormToken'])) {
    $_SESSION['dbFormToken'] = bin2hex(random_bytes(32));
}
$formToken = $_SESSION['dbFormToken'];
$run = false;
$workflowError = null;
$workflow = $_SESSION['dbWorkflow'] ?? null;
$workflowActive = is_array($workflow) && $user
    && $workflow['username'] === $user['username'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $submittedToken = $_POST['formToken'] ?? '';
    if (!is_string($submittedToken) || !hash_equals($formToken, $submittedToken)) {
        $workflowError = 'A sessão expirou. Atualize a página e tente novamente.';
    } elseif (!$user) {
        $workflowError = 'Identifique-se para iniciar uma discussão.';
    } elseif (($_POST['workflowAction'] ?? '') === 'start') {
        if (!$conta) {
            $workflowError = 'Informe o nome do usuário.';
        } else {
            $workflow = $discussion->createWorkflow($conta, $evidence, $defesa, $diff, $user);
            $_SESSION['dbWorkflow'] = $workflow;
            $workflowActive = true;
        }
    } elseif (($_POST['workflowAction'] ?? '') === 'continue' && $workflowActive) {
        $captchaSubmission = [];
        if (isset($_POST['captchaword']) && is_string($_POST['captchaword'])) {
            $captchaSubmission = [
                'captchaid' => is_string($_POST['captchaid'] ?? null) ? $_POST['captchaid'] : '',
                'captchaword' => $_POST['captchaword'],
            ];
            if (($workflow['captchaFailure']['error'] ?? null) === 'forceshowcaptcha') {
                $captchaSubmission['wgConfirmEditForceShowCaptcha'] = true;
            }
        }

        try {
            $discussion->runWorkflowStep($workflow, $captchaSubmission);
            $workflow['current']++;
            unset($workflow['captchaFailure']);
            if ($workflow['current'] >= count($workflow['steps'])) {
                unset($_SESSION['dbWorkflow']);
                $workflow = null;
                $workflowActive = false;
                $run = true;
            } else {
                $_SESSION['dbWorkflow'] = $workflow;
            }
        } catch (ContentRetrievalException $exception) {
            $captchaFailure = $discussion->getCaptchaFailure();
            if (is_array($captchaFailure)) {
                $workflow['captchaFailure'] = $captchaFailure;
                $_SESSION['dbWorkflow'] = $workflow;
                $workflowError = 'A Wikipédia solicitou um hCaptcha para continuar. Resolva o desafio e tente novamente.';
            } else {
                $workflowError = $exception->getMessage();
            }
        }
    }

    if ($workflow !== null && isset($_SESSION['dbWorkflow'])) {
        $workflow = $_SESSION['dbWorkflow'];
        $workflowActive = $user && $workflow['username'] === $user['username'];
    }
}
session_write_close();

$hasSkipCaptcha = $user && in_array('skipcaptcha', $user['rights'], true);
$captchaFailure = $workflow['captchaFailure'] ?? null;
$currentStepNeedsCaptcha = $workflowActive && $discussion->currentStepNeedsCaptcha($workflow);
$showCaptchaWidget = $currentStepNeedsCaptcha && (!$hasSkipCaptcha || is_array($captchaFailure));
$captchaSiteKey = is_array($captchaFailure) && !empty($captchaFailure['key'])
    ? $captchaFailure['key']
    : '898a04de-820c-40d4-95c2-426ebd509dac';
$stepLabels = [
    'new-db' => 'Criar a discussão',
    'add-list' => 'Publicar na lista de pedidos',
    'mr-conduta' => 'Atualizar o painel de pedidos',
    'move-old-db' => 'Arquivar a discussão anterior',
    'disambiguation' => 'Criar a página de desambiguação',
    'mass-message' => 'Solicitar o envio de mensagem em massa',
    'notify-user' => 'Notificar o usuário',
];

?><!DOCTYPE html>
<html lang="pt-BR">
    <head>
        <title>Assistente de abertura de discussões de bloqueio</title>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <link rel="stylesheet" href="./tpar/w3.css">
    </head>
    <body>
        <div class="w3-container" id="menu">
            <div class="w3-content" style="max-width:800px">
                <h5 class="w3-center w3-padding-48"><span class="w3-tag w3-wide">ASSISTENTE DE ABERTURA DE DISCUSSÕES DE BLOQUEIO</span></h5>
                <div class="w3-row-padding w3-center w3-padding-8 w3-margin-top">
                    <div class="w3-container w3-padding-12 w3-card w3-center">
                        <?php if($run): ?>
                            <p>Olá <?=$user['username']?>!</p>
                            <p>Pedido aberto com sucesso!</p>
                            <p>Para abrir um novo pedido, <a href="javascript:window.location.href = window.location.href;">clique aqui</a>.</p>
                        <?php elseif($workflowActive): ?>
                            <p>Olá <?=$user['username']?>!</p>
                            <p>Etapa <?=($workflow['current'] + 1)?> de <?=count($workflow['steps'])?>: <?=$stepLabels[$workflow['steps'][$workflow['current']]]?></p>
                            <?php if($workflowError): ?>
                                <p class="w3-text-red" role="alert"><?=htmlspecialchars($workflowError, ENT_QUOTES, 'UTF-8')?></p>
                            <?php endif; ?>
                        <?php elseif($user): ?>
                            <p>Olá <?=$user['username']?>!</p>
                            <?php if($workflowError): ?>
                                <p class="w3-text-red" role="alert"><?=htmlspecialchars($workflowError, ENT_QUOTES, 'UTF-8')?></p>
                            <?php endif; ?>
                        <?php else: ?>
                            <p>Olá! Você precisará se identificar 
                                <a href="<?=$_SERVER['SCRIPT_NAME']?>?oauth=seek">aqui</a>
                            antes de usar a ferramenta.</p>
                        <?php endif; ?>
                    </div>
                </div>
                <?php if($user && !$run && !$workflowActive) : ?>
                    <div class="w3-row-padding w3-center w3-margin-top">
                        <form method="post">
                            <div class="w3-container w3-padding-48 w3-card">
                                <input type="hidden" name="formToken" value="<?=htmlspecialchars($formToken, ENT_QUOTES, 'UTF-8')?>">
                                <input type="hidden" name="workflowAction" value="start">
                                <p class="w3-center w3-wide">NOME DO USUÁRIO</p>
                                <p class="w3-text-grey">
                                    <input class="w3-input w3-padding-16 w3-border"
                                    type="text" name="conta" placeholder="Usuário" required>
                                </p>
                                <br>
                                <p class="w3-center w3-wide">EVIDÊNCIAS:</p>
                                <p>
                                    <textarea class="w3-input w3-padding-16 w3-border"
                                    id="evidence" name="evidence" rows="4" cols="50"
                                    placeholder="Insira aqui as evidências para a solicitação do bloqueio. Utilize [[wikicode]] e não esqueça de assinar com ~~~~."></textarea>
                                </p>
                                <p class="w3-center w3-wide">PRÉ-VISUALIZAÇÃO:</p>
                                <p id="evidence-preview-status" class="w3-text-grey" role="status" aria-live="polite">A pré-visualização aparecerá aqui.</p>
                                <div id="evidence-preview" class="w3-container w3-border w3-padding-16"></div>
                                <br>
                                <p class="w3-center w3-wide">DEFESA:</p>
                                <p>
                                    <textarea class="w3-input w3-padding-16 w3-border" id="defesa" name="defesa" rows="4" cols="50" placeholder="Insira aqui a defesa, caso fornecida, acompanhada do diff abaixo. Caso contrário, deixe ambos os campos em branco."></textarea>
                                </p>
                                <br>
                                <p class="w3-center w3-wide">DIFF DA DEFESA:</p>
                                <p class="w3-text-grey">
                                    <input class="w3-input w3-padding-16 w3-border"
                                    type="text" name="diff" placeholder="67890123">
                                </p>
                                <p>
                                    <button class="w3-button w3-block w3-black w3-margin-top" type="submit">Abrir discussão de bloqueio</button>
                                </p>
                            </div>
                        </form>
                    </div>
                <?php endif; ?>
                <?php if($workflowActive): ?>
                    <div class="w3-row-padding w3-center w3-margin-top">
                        <form method="post" id="workflow-form">
                            <div class="w3-container w3-padding-24 w3-card">
                                <input type="hidden" name="formToken" value="<?=htmlspecialchars($formToken, ENT_QUOTES, 'UTF-8')?>">
                                <input type="hidden" name="workflowAction" value="continue">
                                <?php if($showCaptchaWidget): ?>
                                    <p>Confirme que você é uma pessoa para autorizar esta edição.</p>
                                    <div id="hcaptcha-widget"></div>
                                    <input type="hidden" name="captchaid" value="">
                                    <input type="hidden" name="captchaword" id="captcha-response">
                                    <p id="captcha-status" role="status" aria-live="polite">Carregando a verificação...</p>
                                    <button class="w3-button w3-block w3-black w3-margin-top" type="submit" id="workflow-submit" disabled>Continuar</button>
                                <?php else: ?>
                                    <button class="w3-button w3-block w3-black w3-margin-top" type="submit">Continuar</button>
                                <?php endif; ?>
                            </div>
                        </form>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <hr>
        <?php include_once('footer.html'); ?>
        <?php if($showCaptchaWidget): ?>
            <script>
                const workflowForm = document.getElementById('workflow-form');
                const captchaResponse = document.getElementById('captcha-response');
                const captchaStatus = document.getElementById('captcha-status');
                const workflowSubmit = document.getElementById('workflow-submit');
                let captchaWidgetId;
                let captchaReady = false;

                window.onHcaptchaLoaded = function() {
                    captchaWidgetId = hcaptcha.render('hcaptcha-widget', {
                        sitekey: '<?=htmlspecialchars($captchaSiteKey, ENT_QUOTES, 'UTF-8')?>',
                        size: 'invisible',
                        callback: function(token) {
                            captchaResponse.value = token;
                            workflowForm.submit();
                        },
                        'expired-callback': function() {
                            captchaResponse.value = '';
                            workflowSubmit.disabled = false;
                            captchaStatus.textContent = 'A verificação expirou. Tente novamente.';
                        },
                        'error-callback': function() {
                            workflowSubmit.disabled = false;
                            captchaStatus.textContent = 'Não foi possível carregar o hCaptcha. Tente novamente.';
                        }
                    });
                    captchaReady = true;
                    workflowSubmit.disabled = false;
                    captchaStatus.textContent = 'Clique em Continuar para executar a verificação.';
                };

                workflowForm.addEventListener('submit', function(event) {
                    if (captchaResponse.value) {
                        return;
                    }
                    event.preventDefault();
                    if (!captchaReady) {
                        captchaStatus.textContent = 'A verificação ainda está carregando.';
                        return;
                    }
                    workflowSubmit.disabled = true;
                    captchaStatus.textContent = 'Verificando...';
                    hcaptcha.execute(captchaWidgetId);
                });
            </script>
            <script async defer src="https://hcaptcha.wikimedia.org/1/api.js?onload=onHcaptchaLoaded&amp;render=explicit&amp;hl=pt"></script>
        <?php endif; ?>
        <script>
            const evidenceInput = document.getElementById('evidence');
            const evidencePreview = document.getElementById('evidence-preview');
            const evidencePreviewStatus = document.getElementById('evidence-preview-status');
            const previewShadow = evidencePreview ? evidencePreview.attachShadow({ mode: 'open' }) : null;
            let previewTimer;
            let previewController;
            let previewRequest = 0;

            if (previewShadow) {
                const previewBaseStyles = document.createElement('style');
                previewBaseStyles.textContent = `
                    .mw-body-content {
                        all: initial;
                        box-sizing: border-box;
                        color: #202122;
                        direction: ltr;
                        display: block;
                        font-family: sans-serif;
                        font-size: 14px;
                        line-height: 1.6;
                        unicode-bidi: isolate;
                    }
                `;
                const previewStylesheet = document.createElement('link');
                previewStylesheet.rel = 'stylesheet';
                previewStylesheet.href = 'https://pt.wikipedia.org/w/load.php?lang=pt&modules=site.styles%7Cskins.vector.styles%7Cmediawiki.skinning.interface%7Cmediawiki.skinning.content.parsoid&only=styles&skin=vector';
                const previewContent = document.createElement('div');
                previewContent.className = 'mw-body-content';
                previewShadow.append(previewBaseStyles, previewStylesheet, previewContent);
            }

            if (evidenceInput) {
                evidenceInput.addEventListener('input', () => {
                    clearTimeout(previewTimer);
                    if (previewController) {
                        previewController.abort();
                        previewController = null;
                    }

                    const request = ++previewRequest;
                    const wikitext = evidenceInput.value;
                    previewShadow.querySelector('.mw-body-content').replaceChildren();

                    if (!wikitext.trim()) {
                        evidencePreviewStatus.textContent = 'A pré-visualização aparecerá aqui.';
                        return;
                    }

                    evidencePreviewStatus.textContent = 'Aguardando para gerar a pré-visualização...';
                    previewTimer = setTimeout(async () => {
                        const controller = new AbortController();
                        previewController = controller;
                        evidencePreviewStatus.textContent = 'Gerando pré-visualização...';

                        const params = new URLSearchParams({
                            action: 'parse',
                            format: 'json',
                            formatversion: '2',
                            prop: 'text|modules|jsconfigvars',
                            preview: 'true',
                            title: 'Wikipedia:Pedidos a administradores/Discussão de bloqueio/Pré-visualização',
                            text: wikitext,
                            origin: '*'
                        });

                        try {
                            const response = await fetch(`https://pt.wikipedia.org/w/api.php?${params}`, {
                                signal: controller.signal
                            });
                            if (!response.ok) {
                                throw new Error(`A API respondeu com o status ${response.status}.`);
                            }

                            const data = await response.json();
                            if (data.error) {
                                throw new Error(data.error.info || 'A API não conseguiu interpretar o código wiki.');
                            }
                            if (request !== previewRequest) {
                                return;
                            }

                            const styleModules = [
                                'site.styles',
                                'skins.vector.styles',
                                'mediawiki.skinning.interface',
                                'mediawiki.skinning.content.parsoid',
                                ...data.parse.modulestyles
                            ];
                            const styleParams = new URLSearchParams({
                                lang: 'pt',
                                modules: [...new Set(styleModules)].join('|'),
                                only: 'styles',
                                skin: 'vector'
                            });
                            previewShadow.querySelector('link').href =
                                `https://pt.wikipedia.org/w/load.php?${styleParams}`;

                            const parsedPreview = new DOMParser().parseFromString(data.parse.text, 'text/html');
                            parsedPreview.querySelectorAll('a[href^="/"]').forEach(link => {
                                link.href = new URL(link.getAttribute('href'), 'https://pt.wikipedia.org').href;
                            });
                            previewShadow.querySelector('.mw-body-content').replaceChildren(...parsedPreview.body.childNodes);
                            evidencePreviewStatus.textContent = 'Pré-visualização atualizada.';
                        } catch (error) {
                            if (error.name === 'AbortError' || request !== previewRequest) {
                                return;
                            }

                            evidencePreviewStatus.textContent = `Não foi possível gerar a pré-visualização: ${error.message}`;
                        }
                    }, 500);
                });
            }
        </script>
    </body>
</html>