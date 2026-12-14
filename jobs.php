<?php

require_once __DIR__ . '/bin/job-monitor.php';
require_once __DIR__ . '/bin/job-diagnostics.php';

header('Cache-Control: no-store');
$jobs = JobMonitor::jobs();
$diagnosticJobs = JobDiagnostics::jobs();
$activeTab = $_GET['tab'] ?? 'runs';
if (!in_array($activeTab, ['runs', 'diagnostics'], true)) {
    http_response_code(400);
    exit('Aba inválida.');
}
$selectedJob = $_GET['job'] ?? '';
if ($activeTab === 'runs' && $selectedJob !== '' && !isset($jobs[$selectedJob])) {
    http_response_code(400);
    exit('Filtro de tarefa inválido.');
}
$runs = $activeTab === 'runs'
    ? JobMonitor::recentRuns($selectedJob === '' ? null : $selectedJob)
    : [];
$diagnostic = null;
$diagnosticError = null;
if ($activeTab === 'diagnostics' && $selectedJob !== '') {
    if (!isset($diagnosticJobs[$selectedJob])) {
        http_response_code(400);
        exit('Diagnóstico indisponível para a tarefa selecionada.');
    }

    try {
        $diagnostic = JobDiagnostics::run($selectedJob);
    } catch (Throwable $exception) {
        $diagnosticError = $exception->getMessage();
        http_response_code(502);
    }
}

function escapeHtml(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
?>
<!doctype html>
<html lang="pt">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Execuções do Alberobot</title>
    <style>
        body { font: 16px system-ui, sans-serif; margin: 2rem auto; max-width: 1100px; padding: 0 1rem; color: #202122; }
        h1 { margin-bottom: .25rem; }
        .muted { color: #54595d; }
        nav { border-bottom: 1px solid #a2a9b1; display: flex; gap: 1rem; margin: 1.5rem 0; }
        nav a { color: #36c; padding: .5rem; text-decoration: none; }
        nav a.active { border-bottom: 3px solid #36c; font-weight: 700; }
        form { margin: 1rem 0; }
        select, button { font: inherit; padding: .4rem; }
        article { border: 1px solid #a2a9b1; border-radius: .25rem; margin: 1rem 0; padding: 1rem; }
        article.success { border-left: 5px solid #14866d; }
        article.failed { border-left: 5px solid #d73333; }
        article.running { border-left: 5px solid #36c; }
        article.pending { border-left: 5px solid #a2a9b1; }
        article.approved { border-left: 5px solid #14866d; }
        article.rejected, article.invalid { border-left: 5px solid #d73333; }
        article.not_pending { border-left: 5px solid #72777d; }
        h2 { font-size: 1.1rem; margin: 0 0 .4rem; }
        pre { background: #f8f9fa; border: 1px solid #eaecf0; max-height: 28rem; overflow: auto; padding: .75rem; white-space: pre-wrap; overflow-wrap: anywhere; }
        summary { cursor: pointer; font-weight: 600; }
        .counts { display: flex; flex-wrap: wrap; gap: .75rem; }
        .counts span { background: #f8f9fa; border: 1px solid #eaecf0; border-radius: .25rem; padding: .5rem .75rem; }
        .error { background: #fee7e6; border: 1px solid #d73333; padding: .75rem; }
    </style>
</head>
<body>
    <h1>Execuções do Alberobot</h1>
    <nav aria-label="Seções do painel">
        <a class="<?= $activeTab === 'runs' ? 'active' : '' ?>" href="?tab=runs">Execuções</a>
        <a class="<?= $activeTab === 'diagnostics' ? 'active' : '' ?>" href="?tab=diagnostics">Diagnóstico detalhado</a>
    </nav>

    <?php if ($activeTab === 'runs'): ?>
        <p class="muted">Histórico das últimas 50 execuções e respetivos logs.</p>
        <form method="get">
            <input type="hidden" name="tab" value="runs">
            <label for="job">Tarefa:</label>
            <select id="job" name="job">
                <option value="">Todas</option>
                <?php foreach ($jobs as $id => $job): ?>
                    <option value="<?= escapeHtml($id) ?>" <?= $selectedJob === $id ? 'selected' : '' ?>><?= escapeHtml($job['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit">Filtrar</button>
        </form>

        <?php if ($runs === []): ?>
            <p>Nenhuma execução registrada.</p>
        <?php endif; ?>

        <?php foreach ($runs as $run): ?>
            <article class="<?= escapeHtml($run['status']) ?>">
                <h2><?= escapeHtml($run['job_name'] ?? $run['job']) ?> — <?= escapeHtml($run['status']) ?></h2>
                <p class="muted">
                    Início: <?= escapeHtml($run['started_at']) ?>
                    <?php if (!empty($run['finished_at'])): ?>
                        · Fim: <?= escapeHtml($run['finished_at']) ?>
                    <?php endif; ?>
                    <?php if (isset($run['exit_code'])): ?>
                        · Código: <?= escapeHtml((string)$run['exit_code']) ?>
                    <?php endif; ?>
                </p>
                <details>
                    <summary>Ver log</summary>
                    <pre><?= escapeHtml(JobMonitor::readLog($run['id'])) ?></pre>
                </details>
            </article>
        <?php endforeach; ?>
    <?php else: ?>
        <p class="muted">O diagnóstico é calculado ao abrir esta aba para a tarefa escolhida. Ele consulta dados atuais em modo somente leitura e não executa o bot agendado. Algumas análises são limitadas para evitar consultas excessivas.</p>
        <form method="get">
            <input type="hidden" name="tab" value="diagnostics">
            <label for="diagnostic-job">Tarefa:</label>
            <select id="diagnostic-job" name="job" required>
                <option value="">Selecione uma tarefa</option>
                <?php foreach ($diagnosticJobs as $id => $job): ?>
                    <option value="<?= escapeHtml($id) ?>" <?= $selectedJob === $id ? 'selected' : '' ?>><?= escapeHtml($job['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit">Analisar agora</button>
        </form>
        <?php if ($selectedJob === ''): ?>
            <p>Selecione um bot para analisar seu estado atual. A análise não publica, edita, bloqueia nem envia notificações.</p>
        <?php elseif ($diagnosticError !== null): ?>
            <p class="error">Não foi possível gerar o diagnóstico: <?= escapeHtml($diagnosticError) ?></p>
        <?php elseif ($diagnostic !== null): ?>
            <h2><?= escapeHtml($diagnosticJobs[$selectedJob]['name']) ?></h2>
            <p class="muted">Página: <a href="https://pt.wikipedia.org/wiki/<?= rawurlencode(str_replace(' ', '_', $diagnostic['page'])) ?>"><?= escapeHtml($diagnostic['page']) ?></a> · Consultado em <?= escapeHtml($diagnostic['checked_at']) ?></p>
            <div class="counts" aria-label="Resumo do diagnóstico">
                <?php foreach ($diagnostic['summary'] as $label => $value): ?>
                    <span><?= escapeHtml((string)$label) ?>: <?= escapeHtml(is_scalar($value) ? (string)$value : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></span>
                <?php endforeach; ?>
            </div>
            <?php foreach ($diagnostic['items'] as $item): ?>
                <article class="<?= escapeHtml($item['status'] ?? 'pending') ?>">
                    <h2><?= escapeHtml($item['article'] ?? 'Item') ?> — <?= escapeHtml($item['status'] ?? 'pending') ?></h2>
                    <p><?= escapeHtml($item['reason'] ?? '') ?></p>
                    <?php
                    $details = $item['details'] ?? array_diff_key($item, array_flip(['article', 'status', 'reason', 'heading']));
                    if ($details !== []):
                    ?>
                        <p class="muted"><?= escapeHtml(json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?></p>
                    <?php endif; ?>
                </article>
            <?php endforeach; ?>
        <?php endif; ?>
    <?php endif; ?>
</body>
</html>
