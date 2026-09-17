<?php
require_once __DIR__ . '/../config.php';

class ParserError extends RuntimeException {}

/**
 * Запускает Python-парсер отчёта как отдельный процесс и возвращает разобранные данные.
 * PHP-FPM/CGI-окружение веб-сервера обычно не наследует PATH/HOME из интерактивного
 * shell, поэтому окружение процесса задаётся явно.
 */
function parse_report_pdf(string $pdfPath): array
{
    $env = [
        'PATH' => dirname(PYTHON_BIN) . ':/usr/bin:/bin',
        'HOME' => PYTHON_HOME,
        'PYTHONPATH' => PYTHON_USER_SITE_PACKAGES,
    ];

    $cmd = [PYTHON_BIN, PARSER_SCRIPT, $pdfPath];
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open($cmd, $descriptors, $pipes, null, $env);

    if (!is_resource($process)) {
        throw new ParserError('Не удалось запустить процесс парсера');
    }

    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    if ($exitCode !== 0) {
        throw new ParserError('Парсер завершился с ошибкой: ' . trim($stderr ?: $stdout));
    }

    $data = json_decode($stdout, true);
    if (!is_array($data)) {
        throw new ParserError('Парсер вернул некорректный JSON: ' . substr($stdout, 0, 500));
    }
    if (isset($data['error'])) {
        throw new ParserError('Ошибка разбора PDF: ' . $data['error']);
    }

    return $data;
}
