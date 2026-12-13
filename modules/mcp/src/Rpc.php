<?php

namespace Pms\Modules\Mcp;

/**
 * The MCP endpoint (Model Context Protocol, "Streamable HTTP" transport):
 * module.php?m=mcp&e=rpc takes JSON-RPC messages by POST and answers with
 * JSON. Only what a client needs for tools is implemented: initialize,
 * ping, tools/list and tools/call. There is no event stream (GET answers
 * 405), which the protocol allows.
 *
 * Every request needs "Authorization: Bearer <token>" (Tokens), and HTTPS:
 * the token must not travel in the clear. Only local addresses may use
 * plain HTTP, for tests.
 */
final class Rpc
{
    private const VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    private const MAX_BODY = 14 * 1048576;

    private const INSTRUCTIONS = 'Inhalte einer PMS-Website (Kategorien, Unterkategorien, Inhalte). '
        . 'Lies mit get_item, bevor Du änderst, und ändere nur, was verlangt ist. Neue Inhalte sind zunächst nicht veröffentlicht. '
        . 'Bilder: erst upload_image (kleine Bilder; große Fotos als Datei per curl an module.php?m=mcp&e=upload, Feld image), dann <img src="images/uploads/NAME" alt="..."> in den Inhalt oder set_item_image als Titelbild. '
        . 'Das Aussehen steckt in Template-Dateien (template.html, style.css): list_template_files, get_template_file, update_template_file - nur mit dem Recht Design, eigene Anpassungen in style.css. '
        . 'Inhalte sind HTML. Enthält ein Inhalt [php]- oder [code]-Blöcke, lass diese unverändert, außer die Änderung betrifft sie ausdrücklich.';

    public static function handle(): void
    {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            self::plain(405, 'Nur POST');
        }
        $token = self::authenticate();

        $body = (string)file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
        if (strlen($body) > self::MAX_BODY) {
            self::plain(413, 'Anfrage zu groß');
        }
        $message = json_decode($body, true);
        if (!is_array($message) || $message === []) {
            self::json(self::error(null, -32700, 'Kein gültiges JSON'), 400);
        }

        // A batch is a list of messages; a single message is an object
        $batch = array_is_list($message);
        $answers = [];
        foreach ($batch ? $message : [$message] as $one) {
            $answer = self::dispatch($token, $one);
            if ($answer !== null) {
                $answers[] = $answer;
            }
        }

        if ($answers === []) {
            // Only notifications: nothing to answer
            http_response_code(202);
            exit;
        }
        self::json($batch ? $answers : $answers[0]);
    }

    /**
     * The token of the request, after the checks every endpoint of the
     * module needs: HTTPS, and a valid bearer token. Answers 400/401 and
     * ends the script otherwise.
     */
    public static function authenticate(): object
    {
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        if (!self::secureTransport()) {
            self::plain(400, 'Nur über HTTPS');
        }
        $token = Tokens::find(self::secret());
        if ($token === null) {
            header('WWW-Authenticate: Bearer realm="pms"');
            self::plain(401, 'Token fehlt oder ist ungültig');
        }
        return $token;
    }

    /**
     * @return array<string, mixed>|null Null for a notification
     */
    private static function dispatch(object $token, mixed $message): ?array
    {
        if (!is_array($message) || ($message['jsonrpc'] ?? '') !== '2.0' || !is_string($message['method'] ?? null)) {
            return self::error(null, -32600, 'Ungültige Anfrage');
        }
        $notification = !array_key_exists('id', $message);
        $id = $message['id'] ?? null;
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        $result = match ($message['method']) {
            'initialize' => [
                'protocolVersion' => in_array($params['protocolVersion'] ?? '', self::VERSIONS, true) ? $params['protocolVersion'] : self::VERSIONS[0],
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => ['name' => 'pms', 'version' => '1.0'],
                'instructions' => self::INSTRUCTIONS,
            ],
            'ping' => new \stdClass(),
            'tools/list' => ['tools' => Tools::listFor($token)],
            'tools/call' => self::call($token, $params),
            default => null,
        };

        if ($notification) {
            return null;
        }
        return $result === null
            ? self::error($id, -32601, 'Unbekannte Methode')
            : ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @param array<mixed> $params */
    private static function call(object $token, array $params): array
    {
        $name = is_string($params['name'] ?? null) ? $params['name'] : '';
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        try {
            $result = Tools::call($token, $name, $arguments);
            return ['content' => [['type' => 'text', 'text' => self::encode($result)]]];
        } catch (ToolError $error) {
            return ['content' => [['type' => 'text', 'text' => $error->getMessage()]], 'isError' => true];
        } catch (\Throwable $error) {
            error_log('PMS MCP ' . $name . ': ' . get_class($error) . ': ' . $error->getMessage());
            return ['content' => [['type' => 'text', 'text' => 'Interner Fehler im Werkzeug ' . $name . '.']], 'isError' => true];
        }
    }

    /** The secret of "Authorization: Bearer ...", empty if there is none. */
    private static function secret(): string
    {
        $header = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if ($header === '' && function_exists('getallheaders')) {
            foreach (getallheaders() as $name => $value) {
                if (strcasecmp((string)$name, 'Authorization') === 0) {
                    $header = (string)$value;
                }
            }
        }
        return preg_match('/^Bearer\s+(\S+)$/i', trim($header), $match) === 1 ? $match[1] : '';
    }

    private static function secureTransport(): bool
    {
        if ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') {
            return true;
        }
        $host = strtolower((string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
        return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
    }

    /** @return array<string, mixed> */
    private static function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }

    private static function encode(mixed $data): string
    {
        return (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public static function json(mixed $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo self::encode($data);
        exit;
    }

    public static function plain(int $status, string $text): never
    {
        http_response_code($status);
        header('Content-Type: text/plain; charset=utf-8');
        echo $text;
        exit;
    }
}
