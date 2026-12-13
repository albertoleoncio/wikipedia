<?php

class JobMonitor
{
    public static function jobs(): array
    {
        return [
            'blockbadnames' => ['name' => 'Nomes impróprios bloqueados', 'script' => 'blockbadnames.php'],
            'blockcatch' => ['name' => 'Monitor de edições de IP', 'script' => 'blockcatch.php'],
            'blockrequest' => ['name' => 'Pedidos de bloqueio', 'script' => 'blockrequest.php'],
            'blockreverts' => ['name' => 'Reversões de autorrevisores', 'script' => 'blockreverts.php'],
            'blockrollback' => ['name' => 'Bloqueios inadequados por reversores', 'script' => 'blockrollback.php'],
            'sabiaque' => ['name' => 'Sabia que', 'script' => 'sabiaque.php'],
            'eatuais' => ['name' => 'Eventos atuais', 'script' => 'eatuais.php'],
            'urcold' => ['name' => 'Arquivos de conteúdo restrito', 'script' => 'urcold.php'],
            'cleanupusercategories' => ['name' => 'Categorias em páginas de usuário', 'script' => 'cleanupusercategories.php'],
            'fnc' => ['name' => 'Fontes não confiáveis', 'script' => 'fnc.php'],
            'editnoticesbot' => ['name' => 'Editnotices', 'script' => 'editnoticesbot.php'],
            'working' => ['name' => 'Transcrições recentes', 'script' => 'working.php'],
            'ead' => ['name' => 'Artigo em destaque', 'script' => 'ead.php'],
            'potd' => ['name' => 'Imagem do dia', 'script' => 'potd.php'],
        ];
    }

    public static function runsDirectory(): string
    {
        $configuredDirectory = getenv('ALBEROBOT_RUNS_DIR');
        if ($configuredDirectory !== false && $configuredDirectory !== '') {
            return $configuredDirectory;
        }

        $homeDirectory = getenv('HOME');
        if ($homeDirectory === false || $homeDirectory === '') {
            throw new RuntimeException('Configure ALBEROBOT_RUNS_DIR ou HOME para armazenar o histórico.');
        }

        return $homeDirectory . DIRECTORY_SEPARATOR . '.alberobot-runs';
    }

    public static function ensureRunsDirectory(): string
    {
        $directory = self::runsDirectory();
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException("Não foi possível criar o diretório de execuções: {$directory}");
        }
        if (!chmod($directory, 0700)) {
            throw new RuntimeException("Não foi possível restringir as permissões do diretório de execuções: {$directory}");
        }

        return $directory;
    }

    public static function createRun(string $jobId): array
    {
        $job = self::jobs()[$jobId];
        $directory = self::ensureRunsDirectory();
        $id = gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(5));

        $run = [
            'id' => $id,
            'job' => $jobId,
            'job_name' => $job['name'],
            'script' => $job['script'],
            'started_at' => gmdate(DATE_ATOM),
            'finished_at' => null,
            'status' => 'running',
            'exit_code' => null,
        ];
        $logPath = $directory . DIRECTORY_SEPARATOR . $id . '.log';
        if (file_put_contents($logPath, '', LOCK_EX) === false) {
            throw new RuntimeException("Não foi possível criar o log da execução {$id}.");
        }
        if (!chmod($logPath, 0600)) {
            throw new RuntimeException("Não foi possível restringir as permissões do log {$id}.");
        }
        self::writeRun($directory, $run);

        return $run;
    }

    public static function finishRun(array $run, int $exitCode): array
    {
        $run['finished_at'] = gmdate(DATE_ATOM);
        $run['exit_code'] = $exitCode;
        $run['status'] = $exitCode === 0 ? 'success' : 'failed';
        self::writeRun(self::ensureRunsDirectory(), $run);

        return $run;
    }

    public static function appendLog(string $id, string $message, string $level = 'SCRIPT'): void
    {
        if (!in_array($level, ['INFO', 'SCRIPT', 'ERROR'], true)) {
            throw new InvalidArgumentException("Nível de log inválido: {$level}");
        }

        $directory = self::runsDirectory();
        if (!is_dir($directory)) {
            throw new RuntimeException("O diretório de execuções não existe: {$directory}");
        }
        $path = $directory . DIRECTORY_SEPARATOR . $id . '.log';
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');
        $lines = preg_split('/\r\n|\r|\n/', $message);
        $formatted = '';
        foreach ($lines as $line) {
            $formatted .= "{$timestamp} [{$level}] {$line}" . PHP_EOL;
        }

        if (file_put_contents($path, $formatted, FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException("Não foi possível escrever no log da execução {$id}.");
        }
    }

    public static function recentRuns(?string $jobId = null): array
    {
        $directory = self::ensureRunsDirectory();
        $files = scandir($directory);
        if ($files === false) {
            throw new RuntimeException("Não foi possível ler o diretório de execuções: {$directory}");
        }

        $runs = [];
        foreach ($files as $file) {
            if (!preg_match('/^[0-9]{8}T[0-9]{6}Z-[a-f0-9]{10}\.json$/', $file)) {
                continue;
            }

            $contents = file_get_contents($directory . DIRECTORY_SEPARATOR . $file);
            if ($contents === false) {
                throw new RuntimeException("Não foi possível ler o registro de execução {$file}.");
            }

            $run = json_decode($contents, true);
            if (!is_array($run) || !isset($run['id'], $run['job'], $run['status'])) {
                continue;
            }
            if ($jobId === null || $run['job'] === $jobId) {
                $runs[] = $run;
            }
        }

        usort($runs, static function (array $left, array $right): int {
            return strcmp($right['started_at'] ?? '', $left['started_at'] ?? '');
        });

        return array_slice($runs, 0, 50);
    }

    public static function readLog(string $id): string
    {
        if (!preg_match('/^[0-9]{8}T[0-9]{6}Z-[a-f0-9]{10}$/', $id)) {
            throw new InvalidArgumentException('Identificador de execução inválido.');
        }

        $path = self::runsDirectory() . DIRECTORY_SEPARATOR . $id . '.log';
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Não foi possível abrir o log da execução {$id}.");
        }

        $size = filesize($path);
        if ($size !== false && $size > 65536) {
            if (fseek($handle, -65536, SEEK_END) !== 0) {
                fclose($handle);
                throw new RuntimeException("Não foi possível posicionar a leitura do log {$id}.");
            }
            $log = "[Log truncado; exibindo os últimos 64 KiB]" . PHP_EOL . stream_get_contents($handle);
        } else {
            $log = stream_get_contents($handle);
        }
        fclose($handle);

        if ($log === false) {
            throw new RuntimeException("Não foi possível ler o log da execução {$id}.");
        }

        return $log;
    }

    private static function writeRun(string $directory, array $run): void
    {
        $path = $directory . DIRECTORY_SEPARATOR . $run['id'] . '.json';
        $temporaryPath = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $json = json_encode($run, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false || file_put_contents($temporaryPath, $json, LOCK_EX) === false) {
            throw new RuntimeException("Não foi possível gravar o registro da execução {$run['id']}.");
        }

        if (!chmod($temporaryPath, 0600)) {
            unlink($temporaryPath);
            throw new RuntimeException("Não foi possível restringir as permissões do registro {$run['id']}.");
        }
        if (!rename($temporaryPath, $path)) {
            unlink($temporaryPath);
            throw new RuntimeException("Não foi possível publicar o registro da execução {$run['id']}.");
        }
    }
}
