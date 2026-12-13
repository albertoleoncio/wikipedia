<?php

require_once __DIR__ . '/cli-guard.php';
require_once __DIR__ . '/job-monitor.php';

$jobId = $argv[1] ?? '';
$jobs = JobMonitor::jobs();
if (!isset($jobs[$jobId])) {
    fwrite(STDERR, 'Uso: php bin/run-job.php <job>; jobs válidos: ' . implode(', ', array_keys($jobs)) . PHP_EOL);
    exit(2);
}

$run = null;
$process = null;
$outputPipe = null;
try {
    $run = JobMonitor::createRun($jobId);
    JobMonitor::appendLog($run['id'], "Iniciando {$jobs[$jobId]['name']} ({$jobs[$jobId]['script']})", 'INFO');
    $projectRoot = dirname(__DIR__);
    $scriptPath = $projectRoot . DIRECTORY_SEPARATOR . $jobs[$jobId]['script'];
    if (!is_file($scriptPath)) {
        throw new RuntimeException("Script não encontrado: {$scriptPath}");
    }

    $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($scriptPath) . ' 2>&1';
    $process = proc_open(
        $command,
        [
            0 => ['file', $nullDevice, 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', $nullDevice, 'a'],
        ],
        $pipes,
        $projectRoot
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Não foi possível iniciar o processo PHP do script.');
    }

    $outputPipe = $pipes[1];
    while (($line = fgets($outputPipe)) !== false) {
        JobMonitor::appendLog($run['id'], rtrim($line, "\r\n"), 'SCRIPT');
    }
    if (!feof($outputPipe)) {
        throw new RuntimeException('Falha ao ler a saída do script.');
    }
    fclose($outputPipe);
    $outputPipe = null;

    $exitCode = proc_close($process);
    $process = null;
    if ($exitCode < 0) {
        $exitCode = 1;
    }

    $run = JobMonitor::finishRun($run, $exitCode);
    JobMonitor::appendLog(
        $run['id'],
        "Finalizado: {$run['status']} (código {$exitCode})",
        $exitCode === 0 ? 'INFO' : 'ERROR'
    );
    fwrite($exitCode === 0 ? STDOUT : STDERR, "{$jobId}: {$run['id']} ({$run['status']}, código {$exitCode})" . PHP_EOL);
    exit($exitCode);
} catch (Throwable $exception) {
    if (is_resource($outputPipe)) {
        fclose($outputPipe);
    }
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    if ($run !== null) {
        JobMonitor::appendLog($run['id'], 'Erro no lançador: ' . $exception->getMessage(), 'ERROR');
        JobMonitor::finishRun($run, 1);
    }
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    exit(1);
}
