<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Services\Activity;
use App\Services\FactusolClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Conector MCP del panel para Claude (solo lectura).
 *
 * Claude lo añade como «conector personalizado» con la dirección secreta
 * https://panel.recambiosparsur.com/mcp/{clave}. La clave se genera en Ajustes y
 * se guarda cifrada; sin clave configurada el conector no existe (404).
 * Habla JSON-RPC 2.0 (MCP, transporte HTTP) y solo permite consultas SELECT.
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
                'instructions' => 'Panel interno de Recambios Parsur conectado a FactuSOL (DELSOL). Solo lectura. '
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

        return [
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
    }

    private function call($id, string $name, array $args): array
    {
        try {
            $data = match ($name) {
                'factusol_consulta' => $this->factusolQuery((string) ($args['sql'] ?? ''), $this->year($args)),
                'factusol_columnas' => $this->factusolColumns((string) ($args['tabla'] ?? ''), $this->year($args)),
                'panel_consulta' => $this->panelQuery((string) ($args['sql'] ?? '')),
                default => throw new \InvalidArgumentException('Herramienta desconocida: '.$name),
            };
            Activity::log('mcp_'.$name, mb_substr(json_encode($args, JSON_UNESCAPED_UNICODE), 0, 500), null);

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
