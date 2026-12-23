<?php
declare(strict_types=1);

final class ExperimentalDemo
{
    public static function enabled(): bool
    {
        $flag = dirname(__DIR__, 2) . '/storage/experimental-demo.enabled';
        return PHP_SAPI === 'cli-server' && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1'
            && is_file($flag) && trim((string)file_get_contents($flag)) === 'sample-only-v1';
    }

    public static function validateResult(string $raw, string $id): array
    {
        $r = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        $actions = ['Increase_duration'=>'Increase', 'Maintain_both'=>'Maintain',
            'Reduce_duration'=>'Reduce', 'Reduce_intensity'=>'Reduce', 'Reduce_both'=>'Reduce'];
        if (!is_array($r) || count($r) !== 5 || ($r['sample_id'] ?? null) !== $id ||
            ($r['model_version'] ?? null) !== 'five_input_adjustment_v2' ||
            !array_key_exists('direction', $r) || !array_key_exists('action', $r)) throw new RuntimeException('Invalid result');
        if (($r['status'] ?? '') === 'simulation_only') {
            if (!is_string($r['action']) || !isset($actions[$r['action']]) || $actions[$r['action']] !== $r['direction']) throw new RuntimeException('Invalid action');
        } elseif (!in_array($r['status'] ?? '', ['invalid_input','policy_withheld','policy_disagreement'], true) ||
            $r['direction'] !== null || $r['action'] !== null) throw new RuntimeException('Invalid withholding');
        return $r;
    }

    public static function runProcess(array $command, string $input, float $timeout = 15): string
    {
        $stdout = tmpfile(); $stderr = tmpfile();
        if (!$stdout || !$stderr) throw new RuntimeException('Process storage unavailable');
        $process = null;
        try {
            $process = proc_open($command, [0=>['pipe','r'], 1=>$stdout, 2=>$stderr], $pipes,
                dirname(__DIR__, 3), null, ['bypass_shell'=>true, 'create_no_window'=>true]);
            if (!is_resource($process)) throw new RuntimeException('Process unavailable');
            fwrite($pipes[0], $input); fclose($pipes[0]);
            $deadline = microtime(true) + $timeout;
            do {
                $state = proc_get_status($process);
                if (!$state['running']) break;
                if (microtime(true) >= $deadline || fstat($stdout)['size'] > 16384 || fstat($stderr)['size'] > 16384) {
                    throw new RuntimeException('Process timeout or excessive output');
                }
                usleep(20000);
            } while (true);
            $closed = proc_close($process); $process = null;
            if (($state['exitcode'] >= 0 ? $state['exitcode'] : $closed) !== 0) throw new RuntimeException('Process failed');
            rewind($stdout); $raw = stream_get_contents($stdout, 16385);
            if ($raw === false || strlen($raw) > 16384) throw new RuntimeException('Invalid output');
            return $raw;
        } finally {
            if (is_resource($process)) { proc_terminate($process); proc_close($process); }
            fclose($stdout); fclose($stderr);
        }
    }

    public static function dispatch(array $config, string $path): never
    {
        if (!self::enabled()) throw new ApiError(404, 'not_found', 'Demo is not enabled on this local server.');
        if ($path === '/experimental-demo') {
            if ($_SERVER['REQUEST_METHOD'] !== 'GET') throw new ApiError(405, 'method_not_allowed', 'Use GET.');
            header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store');
            readfile(dirname(__DIR__, 2) . '/demo/index.html'); exit;
        }
        $samples = json_decode(file_get_contents(dirname(__DIR__, 2).'/demo/samples.json'), true, 16, JSON_THROW_ON_ERROR);
        if ($_SERVER['REQUEST_METHOD'] === 'GET') respond(200, ['data'=>['samples'=>$samples]]);
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') throw new ApiError(405, 'method_not_allowed', 'Use GET or POST.');
        AppSession::start($config); AppSession::checkCsrf($config);
        $body = jsonBody();
        if (array_keys($body) !== ['sample_id'] || !is_string($body['sample_id']) ||
            !in_array($body['sample_id'], array_column($samples, 'id'), true)) {
            throw new ApiError(422, 'invalid_sample', 'Choose a predefined fictional sample. Real records and custom inputs are not accepted.');
        }
        session_write_close();
        $root = dirname(__DIR__, 3);
        try {
            $raw = self::runProcess([$root.'/.venv/Scripts/python.exe', '-B', $root.'/web/demo/predict_sample.py'], json_encode($body, JSON_THROW_ON_ERROR));
            $result = self::validateResult($raw, $body['sample_id']);
        } catch (Throwable) {
            throw new ApiError(503, 'service_unavailable', 'The experimental model service is unavailable. No recommendation was produced.');
        }
        respond(200, ['data'=>$result]);
    }
}
