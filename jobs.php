<?php

require_once __DIR__ . '/bin/job-monitor.php';

header('Cache-Control: no-store');
$jobs = JobMonitor::jobs();
$selectedJob = $_GET['job'] ?? '';
if ($selectedJob !== '' && !isset($jobs[$selectedJob])) {
    http_response_code(400);
    exit('Filtro de tarefa inválido.');
}
$runs = JobMonitor::recentRuns($selectedJob === '' ? null : $selectedJob);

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
        form { margin: 1.5rem 0; }
        select, button { font: inherit; padding: .4rem; }
        article { border: 1px solid #a2a9b1; border-radius: .25rem; margin: 1rem 0; padding: 1rem; }
        article.success { border-left: 5px solid #14866d; }
        article.failed { border-left: 5px solid #d73333; }
        article.running { border-left: 5px solid #36c; }
        h2 { font-size: 1.1rem; margin: 0 0 .4rem; }
        pre { background: #f8f9fa; border: 1px solid #eaecf0; max-height: 28rem; overflow: auto; padding: .75rem; white-space: pre-wrap; overflow-wrap: anywhere; }
        summary { cursor: pointer; font-weight: 600; }
    </style>
</head>
<body>
    <h1>Execuções do Alberobot</h1>
    <p class="muted">Histórico das últimas 50 execuções e respetivos logs.</p>
    <form method="get">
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
</body>
</html>
