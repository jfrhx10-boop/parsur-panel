<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\Activity;
use App\Services\FactusolClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Conector MCP del panel para Claude.
 *
 * Lectura: consultas SELECT a FactuSOL y a la base del panel.
 * Escritura (solo si está activada en Ajustes): panel_peticion lanza una petición interna a
 * cualquier pantalla o acción del panel como el usuario que activó el conector, así que pasa
 * por la misma lógica que usa el equipo (sincronía con FactuSOL, SIGAUS, portes, permisos…).
 *
 * Claude lo añade como «conector personalizado» con la dirección secreta
 * https://panel.recambiosparsur.com/mcp/{clave}. La clave se genera en Ajustes y
 * se guarda cifrada; sin clave configurada el conector no existe (404).
 * Habla JSON-RPC 2.0 (MCP, transporte HTTP).
 */
class McpController extends Controller
{
    private const VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

    private const MAX_ROWS = 500;

    public function handle(Request $request, string $token)
    {
        $this->authorizeToken($token);

        if ($request->isMethod('get')) {
            return response('', 405)->header('Allow', 'POST');
        }

        $msg = json_decode($request->getContent(), true);
        if (! is_array($msg)) {
            return $this->error(null, -32700, 'JSON no válido');
        }

        // Lote de mensajes: se responde a cada uno que lleve id.
        if (array_is_list($msg)) {
            $out = array_values(array_filter(array_map(fn ($m) => is_array($m) ? $this->dispatch($m) : null, $msg)));

            return $out ? response()->json($out) : response('', 202);
        }

        $res = $this->dispatch($msg);

        return $res === null ? response('', 202) : response()->json($res, 200, [], JSON_UNESCAPED_UNICODE);
    }

    private function authorizeToken(string $token): void
    {
        $saved = Setting::get('mcp_token');
        abort_unless($saved && strlen($token) >= 32 && hash_equals($saved, $token), 404);
    }

    private function dispatch(array $m): ?array
    {
        $id = $m['id'] ?? null;
        $method = (string) ($m['method'] ?? '');
        $params = (array) ($m['params'] ?? []);

        // Notificaciones (sin id): no llevan respuesta.
        if (! array_key_exists('id', $m)) {
            return null;
        }

        return match ($method) {
            'initialize' => $this->result($id, [
                'protocolVersion' => in_array($params['protocolVersion'] ?? '', self::VERSIONS, true) ? $params['protocolVersion'] : self::VERSIONS[0],
                'capabilities' => ['tools' => ['listChanged' => false]],
                'serverInfo' => ['name' => 'panel-parsur', 'title' => 'Panel Recambios Parsur', 'version' => '1.0.0'],
                'instructions' => 'Panel interno de Recambios Parsur conectado a FactuSOL (DELSOL). '
                    .(self::canWrite() ? 'Para leer usa las consultas SQL; para cambiar algo usa panel_peticion, que hace lo mismo que el equipo en el panel. ' : 'Solo lectura. ')
                    .'Para saber qué columnas tiene una tabla de FactuSOL, usa factusol_columnas antes de escribir la consulta. '
                    .'Los documentos de cada año están en su ejercicio: para comparar varios años, consulta cada año por separado.',
            ]),
            'ping' => $this->result($id, new \stdClass),
            'tools/list' => $this->result($id, ['tools' => $this->tools()]),
            'tools/call' => $this->call($id, (string) ($params['name'] ?? ''), (array) ($params['arguments'] ?? [])),
            default => $this->error($id, -32601, 'Método no disponible: '.$method),
        };
    }

    private function tools(): array
    {
        $year = ['type' => 'integer', 'description' => 'Ejercicio (año) de FactuSOL. Por defecto, el actual.'];

        $tools = [
            [
                'name' => 'factusol_consulta',
                'title' => 'Consulta SQL a FactuSOL',
                'description' => 'Lanza una consulta SELECT contra la base de FactuSOL de un ejercicio y devuelve las filas (máximo '.self::MAX_ROWS.'). '
                    .'Tablas habituales: F_CLI clientes, F_ART artículos, F_FAM familias, F_PRO proveedores, F_STO stock, '
                    .'F_PRE/F_LPS presupuestos y sus líneas, F_PCL/F_LPC pedidos de cliente y líneas, F_ALB/F_LAL albaranes y líneas, '
                    .'F_FAC/F_LFA facturas y líneas, F_ENT/F_LEN entradas de proveedor y líneas. Solo SELECT; sin punto y coma.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['sql' => ['type' => 'string', 'description' => 'Consulta SELECT.'], 'ejercicio' => $year],
                    'required' => ['sql'],
                ],
                'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'factusol_columnas',
                'title' => 'Columnas de una tabla de FactuSOL',
                'description' => 'Devuelve los nombres de las columnas de una tabla de FactuSOL con un registro de ejemplo.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['tabla' => ['type' => 'string', 'description' => 'Nombre de la tabla, p. ej. F_LFA.'], 'ejercicio' => $year],
                    'required' => ['tabla'],
                ],
                'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
            ],
            [
                'name' => 'panel_consulta',
                'title' => 'Consulta SQL a la base del panel',
                'description' => 'Lanza una consulta SELECT contra la base propia del panel (SQLite): clientes, máquinas y flotas, presupuestos, '
                    .'tareas, proveedores, manuales… Para ver las tablas: SELECT name FROM sqlite_master WHERE type=\'table\'. '
                    .'Para las columnas: SELECT name FROM pragma_table_info(\'tabla\'). Máximo '.self::MAX_ROWS.' filas.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => ['sql' => ['type' => 'string', 'description' => 'Consulta SELECT (o WITH … SELECT).']],
                    'required' => ['sql'],
                ],
                'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
            ],
        ];

        if (self::canWrite()) {
            $tools[] = [
                'name' => 'panel_peticion',
                'title' => 'Acción en el panel',
                'description' => 'Hace una petición interna al panel (panel.recambiosparsur.com) como el usuario que activó el conector, '
                    .'igual que si se pulsara en el panel: GET para ver una pantalla, POST para guardar. Pasa por la lógica del panel, '
                    .'que escribe en FactuSOL cuando toca. Ejemplos: POST /nuevo/presupuesto; POST /presupuestos/{id}/lineas con art, description, qty; '
                    .'POST /presupuestos/{id} con lines[n][price]; POST /presupuestos/{id}/maquina con accion=elegir y machine_id. '
                    .'Las rutas están en routes/web.php del repositorio jfrhx10-boop/parsur-panel. Devuelve el estado, la redirección, '
                    .'los mensajes de aviso o error y el cuerpo (texto o JSON, recortado). Las escrituras en FactuSOL tardan unos segundos en verse.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'metodo' => ['type' => 'string', 'enum' => ['GET', 'POST'], 'description' => 'GET para leer, POST para guardar o ejecutar.'],
                        'ruta' => ['type' => 'string', 'description' => 'Ruta del panel empezando por /, con su consulta si hace falta (p. ej. /presupuestos/123).'],
                        'datos' => ['type' => 'object', 'description' => 'Campos del formulario (POST) o de la consulta (GET). Admite listas y objetos anidados.', 'additionalProperties' => true],
                    ],
                    'required' => ['metodo', 'ruta'],
                ],
                'annotations' => ['readOnlyHint' => false, 'destructiveHint' => true, 'openWorldHint' => false],
            ];
        }

        return $tools;
    }

    public static function canWrite(): bool
    {
        return Setting::get('mcp_write') === '1' && Setting::get('mcp_user_id');
    }

    private function call($id, string $name, array $args): array
    {
        try {
            $data = match ($name) {
                'factusol_consulta' => $this->factusolQuery((string) ($args['sql'] ?? ''), $this->year($args)),
                'factusol_columnas' => $this->factusolColumns((string) ($args['tabla'] ?? ''), $this->year($args)),
                'panel_consulta' => $this->panelQuery((string) ($args['sql'] ?? '')),
                'panel_peticion' => $this->panelRequest((string) ($args['metodo'] ?? 'GET'), (string) ($args['ruta'] ?? ''), (array) ($args['datos'] ?? [])),
                default => throw new \InvalidArgumentException('Herramienta desconocida: '.$name),
            };
            Activity::log('mcp_'.$name, 'Claude: '.mb_substr(json_encode($args, JSON_UNESCAPED_UNICODE), 0, 500), self::canWrite() ? (int) Setting::get('mcp_user_id') : null);

            return $this->result($id, ['content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)]]]);
        } catch (\Throwable $e) {
            return $this->result($id, ['isError' => true, 'content' => [['type' => 'text', 'text' => 'Error: '.$e->getMessage()]]]);
        }
    }

    private function year(array $args): int
    {
        $y = (int) ($args['ejercicio'] ?? date('Y'));

        return ($y >= 2000 && $y <= (int) date('Y') + 1) ? $y : (int) date('Y');
    }

    private static function assertSelect(string $sql): void
    {
        $sql = trim($sql);
        if ($sql === '' || ! preg_match('/^(SELECT|WITH)\b/i', $sql)
            || preg_match('/;|\b(INSERT|UPDATE|DELETE|DROP|ALTER|TRUNCATE|EXEC|ATTACH|DETACH|PRAGMA\s+\w+\s*=|REPLACE\s+INTO|CREATE|VACUUM)\b/i', $sql)) {
            throw new \InvalidArgumentException('Solo se permiten consultas de lectura (SELECT), sin punto y coma.');
        }
    }

    private function trimRows(array $rows): array
    {
        $total = count($rows);

        return $total > self::MAX_ROWS
            ? ['filas' => array_slice($rows, 0, self::MAX_ROWS), 'aviso' => "Se muestran ".self::MAX_ROWS." de $total filas: agrupa o filtra más."]
            : ['filas' => $rows, 'total' => $total];
    }

    private function factusolQuery(string $sql, int $year): array
    {
        self::assertSelect($sql);
        abort_unless(FactusolClient::configured(), 503, 'FactuSOL no está conectado en el panel.');

        return ['ejercicio' => $year] + $this->trimRows((new FactusolClient)->query($year, $sql));
    }

    private function factusolColumns(string $table, int $year): array
    {
        if (! preg_match('/^[A-Z][A-Z0-9_]{1,30}$/i', $table)) {
            throw new \InvalidArgumentException('Nombre de tabla no válido.');
        }
        $rows = (new FactusolClient)->table($year, strtoupper($table), '1=1');
        $first = $rows[0] ?? [];

        return ['tabla' => strtoupper($table), 'ejercicio' => $year, 'registros' => count($rows), 'columnas' => array_keys($first), 'ejemplo' => $first];
    }

    private function panelQuery(string $sql): array
    {
        self::assertSelect($sql);
        $pdo = DB::connection()->getPdo();
        // Por seguridad, la conexión no puede escribir mientras dura la consulta.
        $isSqlite = DB::connection()->getDriverName() === 'sqlite';
        if ($isSqlite) {
            $pdo->exec('PRAGMA query_only = ON');
        }
        try {
            $rows = array_map(fn ($r) => (array) $r, DB::select($sql));
        } finally {
            if ($isSqlite) {
                $pdo->exec('PRAGMA query_only = OFF');
            }
        }

        return $this->trimRows($rows);
    }

    /** Petición interna al panel como el usuario que activó el conector. */
    private function panelRequest(string $method, string $path, array $data): array
    {
        if (! self::canWrite()) {
            throw new \RuntimeException('La edición desde Claude está desactivada en Ajustes.');
        }
        $method = strtoupper($method) === 'POST' ? 'POST' : 'GET';
        if (! str_starts_with($path, '/') || str_starts_with($path, '//') || preg_match('#^/(mcp|entrar|salir|instalar|invitacion|ajustes/claude|usuarios)#i', $path)) {
            throw new \InvalidArgumentException('Ruta no permitida.');
        }
        $user = \App\Models\User::find((int) Setting::get('mcp_user_id'));
        if (! $user) {
            throw new \RuntimeException('El usuario que activó el conector ya no existe: vuelve a generarlo en Ajustes.');
        }

        $original = app('request');
        $sub = \Illuminate\Http\Request::create($path, $method, $data, [], [], [
            'HTTP_ACCEPT' => 'application/json, text/html;q=0.9',
            'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
            'REMOTE_ADDR' => $original->ip(),
        ]);
        $sub->attributes->set('mcp_internal', true);

        $guard = auth()->guard('web');
        $guard->setUser($user);
        try {
            $res = app(\Illuminate\Contracts\Http\Kernel::class)->handle($sub);
        } finally {
            app()->instance('request', $original);
            \Illuminate\Support\Facades\Facade::clearResolvedInstance('request');
        }

        $out = ['estado' => $res->getStatusCode()];
        if ($res->isRedirection()) {
            $out['redirige_a'] = $res->headers->get('Location');
        }
        if ($sub->hasSession()) {
            $ses = $sub->session();
            foreach (['ok', 'error', 'warn', 'info', 'status'] as $k) {
                if ($ses->has($k)) {
                    $out['mensajes'][$k] = $ses->get($k);
                }
            }
            if ($ses->has('errors')) {
                $out['errores'] = $ses->get('errors')->all();
            }
        }
        $body = (string) $res->getContent();
        $type = (string) $res->headers->get('Content-Type');
        if (str_contains($type, 'json')) {
            $json = json_decode($body, true);
            $out['json'] = $json ?? $body;
            if (strlen($body) > 60000) {
                $out['json'] = mb_substr($body, 0, 60000).'… (recortado)';
            }
        } elseif ($body !== '' && ! $res->isRedirection()) {
            $text = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $body);
            $text = preg_replace('#<(br|/p|/div|/tr|/li|/h[1-6])\b[^>]*>#i', "\n", $text);
            $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = trim(preg_replace("/[ \t]+/", ' ', preg_replace("/\n\s*\n+/", "\n", $text)));
            $out['texto'] = mb_strlen($text) > 30000 ? mb_substr($text, 0, 30000).'… (recortado)' : $text;
        }

        return $out;
    }

    private function result($id, $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    private function error($id, int $code, string $message): \Illuminate\Http\JsonResponse|array
    {
        $err = ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];

        return $id === null ? response()->json($err, 400) : $err;
    }
}
