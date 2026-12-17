<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Lee un albarán, factura o abono de proveedor (PDF o foto) con Claude (API de Anthropic) y devuelve
 * sus datos estructurados: cabecera, líneas, portes, totales y dirección de envío.
 * La IA solo lee; las comprobaciones (cuadres, duplicados, catálogo) las hace el panel después.
 */
class AiDocReader
{
    public const MODELS = [
        'claude-sonnet-5-5' => 'Claude Sonnet 5.5 (recomendado)',
        'claude-opus-5-5' => 'Claude Opus 5.5 (máxima precisión, más caro)',
        'claude-haiku-5-5' => 'Claude Haiku 5.5 (más barato)',
    ];

    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    public static function enabled(): bool
    {
        return Setting::get('ai_key') !== null && Setting::get('ai_on', '1') === '1';
    }

    public static function model(): string
    {
        $m = (string) Setting::get('ai_model', 'claude-sonnet-5-5');

        return $m !== '' ? $m : 'claude-sonnet-5-5';
    }

    /**
     * @return array<string,mixed> datos leídos
     *
     * @throws \RuntimeException si no se puede leer
     */
    public static function read(string $path, ?string $mime): array
    {
        $key = Setting::get('ai_key');
        if (! $key) {
            throw new \RuntimeException('Falta la clave de la API de Anthropic (Ajustes → Lectura con IA).');
        }
        if (! Storage::disk('local')->exists($path)) {
            throw new \RuntimeException('No encuentro el archivo subido.');
        }
        $raw = Storage::disk('local')->get($path);
        $block = self::fileBlock($raw, (string) $mime, $path);

        $body = [
            'model' => self::model(),
            'max_tokens' => 16000,
            'system' => self::SYSTEM,
            'tools' => [['name' => 'registrar_documento', 'description' => 'Registra los datos leídos del documento del proveedor.', 'input_schema' => self::schema()]],
            // Los modelos actuales no admiten forzar la herramienta (tool_choice "tool"/"any"): se deja en "auto"
            // y se pide explícitamente que la use; si no la usa, se reintenta abajo.
            'tool_choice' => ['type' => 'auto'],
            'messages' => [['role' => 'user', 'content' => [
                $block,
                ['type' => 'text', 'text' => 'Lee este documento de proveedor completo (todas las páginas) y regístralo llamando a la herramienta registrar_documento. Responde solo con la llamada a la herramienta.'],
            ]]],
        ];

        $res = null;
        $last = '';
        for ($try = 0; $try < 3; $try++) {
            try {
                $res = Http::timeout(110)->connectTimeout(15)->withHeaders([
                    'x-api-key' => $key, 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json',
                ])->post('https://api.anthropic.com/v1/messages', $body);
            } catch (\Throwable $e) {
                $last = 'sin respuesta de la IA ('.$e->getMessage().')';
                $res = null;
                sleep(2 + $try * 3);

                continue;
            }
            if ($res->successful()) {
                $usedTool = collect($res->json('content') ?? [])->contains(fn ($c) => ($c['type'] ?? '') === 'tool_use');
                if ($usedTool || $try === 2) {
                    break;
                }
                $last = 'La IA no ha devuelto los datos del documento.';

                continue;
            }
            $last = self::apiError($res->status(), (string) $res->body());
            if (! in_array($res->status(), [408, 429, 500, 502, 503, 504, 529], true)) {
                throw new \RuntimeException($last);
            }
            sleep(2 + $try * 4);
        }
        if (! $res || ! $res->successful()) {
            throw new \RuntimeException($last ?: 'La IA no ha respondido.');
        }
        $json = $res->json();
        $data = null;
        foreach ($json['content'] ?? [] as $c) {
            if (($c['type'] ?? '') === 'tool_use') {
                $data = $c['input'] ?? null;
            }
        }
        if (! is_array($data)) {
            throw new \RuntimeException('La IA no ha devuelto los datos del documento.');
        }
        if (($json['stop_reason'] ?? '') === 'max_tokens') {
            $data['read_issues'][] = 'Documento muy largo: puede que falten las últimas líneas.';
        }
        self::usage((int) ($json['usage']['input_tokens'] ?? 0), (int) ($json['usage']['output_tokens'] ?? 0));
        $data['_model'] = $json['model'] ?? self::model();

        return $data;
    }

    /** Prueba rápida de la clave (Ajustes). */
    /**
     * Lectura para el taller DLG (a través del enlace firmado de Flota): mismo motor y misma clave,
     * pero con las instrucciones y el esquema que manda DLG. La clave nunca sale de este servidor.
     *
     * @return array<string,mixed>
     */
    public static function readExternal(string $raw, string $mime, string $name, string $system, string $toolName, string $toolDesc, array $schema, string $prompt): array
    {
        $key = Setting::get('ai_key');
        if (! $key || ! self::enabled()) {
            throw new \RuntimeException('La lectura con IA no está activada en el panel de Parsur.');
        }
        $body = [
            'model' => self::model(), 'max_tokens' => 16000, 'system' => $system,
            'tools' => [['name' => $toolName, 'description' => $toolDesc, 'input_schema' => $schema]],
            'tool_choice' => ['type' => 'auto'],
            'messages' => [['role' => 'user', 'content' => [self::fileBlock($raw, $mime, $name), ['type' => 'text', 'text' => $prompt]]]],
        ];
        $res = null;
        $last = '';
        for ($try = 0; $try < 3; $try++) {
            try {
                $res = Http::timeout(110)->connectTimeout(15)->withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json'])
                    ->post('https://api.anthropic.com/v1/messages', $body);
            } catch (\Throwable $e) {
                $last = 'sin respuesta de la IA';
                $res = null;
                sleep(2 + $try * 3);

                continue;
            }
            if ($res->successful()) {
                if (collect($res->json('content') ?? [])->contains(fn ($c) => ($c['type'] ?? '') === 'tool_use') || $try === 2) {
                    break;
                }
                $last = 'La IA no ha devuelto los datos del documento.';

                continue;
            }
            $last = self::apiError($res->status(), (string) $res->body());
            if (! in_array($res->status(), [408, 429, 500, 502, 503, 504, 529], true)) {
                throw new \RuntimeException($last);
            }
            sleep(2 + $try * 4);
        }
        if (! $res || ! $res->successful()) {
            throw new \RuntimeException($last ?: 'La IA no ha respondido.');
        }
        $data = null;
        foreach ($res->json('content') ?? [] as $c) {
            if (($c['type'] ?? '') === 'tool_use') {
                $data = $c['input'] ?? null;
            }
        }
        if (! is_array($data)) {
            throw new \RuntimeException('La IA no ha devuelto los datos del documento.');
        }
        self::usage((int) $res->json('usage.input_tokens'), (int) $res->json('usage.output_tokens'));

        return $data;
    }

    public static function ping(string $key, string $model): string
    {
        $res = Http::timeout(30)->withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01'])
            ->post('https://api.anthropic.com/v1/messages', ['model' => $model, 'max_tokens' => 10, 'messages' => [['role' => 'user', 'content' => 'Responde solo: OK']]]);
        if (! $res->successful()) {
            throw new \RuntimeException(self::apiError($res->status(), (string) $res->body()));
        }

        return (string) ($res->json('model') ?? $model);
    }

    private static function apiError(int $status, string $body): string
    {
        $msg = (string) (json_decode($body, true)['error']['message'] ?? mb_substr($body, 0, 200));

        return match (true) {
            $status === 401 => 'La clave de la API de Anthropic no es válida (revisa Ajustes → Lectura con IA).',
            $status === 403 => 'La clave de la API no tiene permiso: '.$msg,
            $status === 400 && stripos($msg, 'credit') !== false => 'La cuenta de Anthropic no tiene saldo: recárgala en console.anthropic.com.',
            $status === 404 => 'Modelo de IA no disponible ('.self::model().'): elige otro en Ajustes.',
            $status === 429 => 'La IA está saturada o se ha pasado el límite de uso; se reintenta.',
            $status === 529 => 'La IA está sobrecargada ahora mismo.',
            default => "Error de la IA ($status): $msg",
        };
    }

    /** Bloque del archivo para la API: PDF como documento, foto como imagen (reducida si pesa mucho). */
    private static function fileBlock(string $raw, string $mime, string $path): array
    {
        $at = strpos(substr($raw, 0, 1024), '%PDF');
        if ($at !== false || $mime === 'application/pdf' || str_ends_with(strtolower($path), '.pdf')) {
            if ($at) {
                $raw = substr($raw, $at); // bytes basura delante (BYG)
            }

            return ['type' => 'document', 'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($raw)]];
        }
        $info = @getimagesizefromstring($raw);
        $type = $info['mime'] ?? $mime;
        $tooBig = strlen($raw) > 3_700_000 || ($info && max($info[0], $info[1]) > 2600);
        if ((! in_array($type, self::IMAGE_TYPES, true) || $tooBig) && function_exists('imagecreatefromstring')) {
            $img = @imagecreatefromstring($raw);
            if ($img) {
                $w = imagesx($img);
                $h = imagesy($img);
                $k = min(1, 2400 / max($w, $h));
                if ($k < 1) {
                    $dst = imagecreatetruecolor((int) round($w * $k), (int) round($h * $k));
                    imagecopyresampled($dst, $img, 0, 0, 0, 0, imagesx($dst), imagesy($dst), $w, $h);
                    $img = $dst;
                }
                ob_start();
                imagejpeg($img, null, 88);
                $raw = (string) ob_get_clean();
                $type = 'image/jpeg';
            }
        }
        if (! in_array($type, self::IMAGE_TYPES, true)) {
            throw new \RuntimeException('Este formato de imagen ('.$type.') no se puede mandar a la IA: súbelo en PDF, JPG o PNG.');
        }

        return ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => $type, 'data' => base64_encode($raw)]];
    }

    /** Uso del mes (documentos y tokens) para verlo en Ajustes. */
    private static function usage(int $in, int $out): void
    {
        $k = 'ai_usage_'.now('Europe/Madrid')->format('Y_m');
        $u = json_decode((string) Setting::get($k, '{}'), true) ?: [];
        $u['docs'] = ($u['docs'] ?? 0) + 1;
        $u['in'] = ($u['in'] ?? 0) + $in;
        $u['out'] = ($u['out'] ?? 0) + $out;
        Setting::put($k, json_encode($u));
    }

    public static function monthUsage(): array
    {
        return json_decode((string) Setting::get('ai_usage_'.now('Europe/Madrid')->format('Y_m'), '{}'), true) ?: [];
    }

    private const SYSTEM = <<<'TXT'
Eres el administrativo de compras de RECAMBIOS PARSUR, S.L. (NIF B56111172, Córdoba), distribuidor de recambios de maquinaria.
Te llega un documento de un PROVEEDOR (albarán, factura o abono) en PDF o foto. Tu trabajo es leerlo con exactitud para meterlo en el programa de gestión.

Reglas:
- RECAMBIOS PARSUR es siempre el CLIENTE/comprador, nunca el proveedor. El proveedor es quien emite el documento (logotipo, cabecera, pie con su dirección, su NIF/CIF).
- Copia los datos tal cual están impresos. No inventes nada. Si algo no se lee o no aparece, déjalo vacío o null y explícalo en read_issues.
- number: el número del propio documento (albarán/factura/abono). No confundir con el nº de pedido, presupuesto, cliente o «su referencia».
- date: la fecha del documento (no la de vencimiento ni la de entrega), en formato AAAA-MM-DD.
- Líneas: una por cada artículo, de TODAS las páginas, en orden. No repitas líneas de «suma y sigue», subtotales ni cabeceras repetidas.
  · ref: el código de artículo del proveedor exactamente como aparece (con puntos, guiones, barras y espacios), sin las llamadas a notas al pie: «1S1164 (1)» es 1S1164. Si la línea no tiene código, "".
  · description: la descripción del artículo, sin el lote ni la ubicación de almacén.
  · qty: unidades servidas/facturadas. En un abono o devolución las cantidades van en NEGATIVO.
  · unit_price: precio unitario antes de descuentos (null si el documento no lleva precios).
  · discount_pct y discount2_pct: descuentos de la línea en % (0 si no hay).
  · net_total: importe de la línea tal como aparece impreso, ya con descuentos (null si no lo pone).
  · type: "item" para artículos; "shipping" para portes/transporte/envío; "fee" para tasas (SIGAUS, ecotasa, recargos, embalaje); "discount" para descuentos globales o pronto pago que restan (importe negativo).
  · Los portes «incluidos» o sin importe van como shipping con net_total 0.
  · Los renglones que son solo texto (observaciones, «ENVIAR A», «SIN ALBARÁN», «Su pedido», números de serie sueltos, notas) NO son líneas: resúmelos en notes.
- Números: decimales con punto (1234.56), sin símbolo de moneda ni separador de miles. Respeta todos los decimales impresos.
- shipping_cost: portes cobrados en el pie del documento que no estén ya como línea (si no hay, 0).
- base: base imponible total; vat_amount: cuota de IVA total; total: total del documento con IVA (tal como figuran impresos).
- ship_to: SOLO si la mercancía se envía a una dirección que NO es de Recambios Parsur (envío directo a un cliente). Copia nombre, dirección, código postal, población, provincia y teléfono. Si va a Recambios Parsur, null.
- related_docs: si es una factura que agrupa albaranes, los números de esos albaranes; también el nº de pedido/presupuesto que figure.
- read_issues: cualquier cosa dudosa (borroso, cortado, números que no cuadran en el propio documento, páginas que faltan). Vacío si todo está claro.
TXT;

    private static function schema(): array
    {
        $num = ['type' => ['number', 'null']];
        $str = ['type' => ['string', 'null']];

        return [
            'type' => 'object',
            'properties' => [
                'doc_type' => ['type' => 'string', 'enum' => ['albaran', 'factura', 'abono'], 'description' => 'Tipo de documento'],
                'supplier_name' => $str,
                'supplier_nif' => $str,
                'number' => $str,
                'date' => ['type' => ['string', 'null'], 'description' => 'AAAA-MM-DD'],
                'related_docs' => ['type' => 'array', 'items' => ['type' => 'string']],
                'lines' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => [
                        'ref' => ['type' => 'string'], 'description' => ['type' => 'string'],
                        'qty' => ['type' => 'number'], 'unit_price' => $num, 'discount_pct' => $num, 'discount2_pct' => $num, 'net_total' => $num,
                        'type' => ['type' => 'string', 'enum' => ['item', 'shipping', 'fee', 'discount']],
                    ],
                    'required' => ['ref', 'description', 'qty', 'unit_price', 'net_total', 'type'],
                ]],
                'shipping_cost' => $num,
                'base' => $num,
                'vat_amount' => $num,
                'total' => $num,
                'ship_to' => ['type' => ['object', 'null'], 'properties' => [
                    'name' => $str, 'address' => $str, 'postcode' => $str, 'city' => $str, 'province' => $str, 'phone' => $str,
                ]],
                'notes' => ['type' => 'string'],
                'read_issues' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
            'required' => ['doc_type', 'supplier_name', 'supplier_nif', 'number', 'date', 'lines', 'base', 'vat_amount', 'total', 'ship_to', 'read_issues'],
        ];
    }

    /**
     * Saca los datos de un cliente de un texto pegado (mensaje de WhatsApp o correo).
     *
     * @return array<string,string>
     */
    public static function customerFromText(string $text): array
    {
        $key = Setting::get('ai_key');
        if (! $key || ! self::enabled()) {
            throw new \RuntimeException('La lectura con IA no está activada.');
        }
        $schema = ['type' => 'object', 'properties' => [
            'name' => ['type' => 'string', 'description' => 'Nombre fiscal: persona (nombre y apellidos) o razón social de la empresa'],
            'nif' => ['type' => 'string', 'description' => 'DNI, NIE o CIF sin espacios ni guiones, en mayúsculas'],
            'address' => ['type' => 'string', 'description' => 'Calle, número, piso o polígono/parcela de la dirección FISCAL (o la única que haya), sin código postal ni población'],
            'postcode' => ['type' => 'string'], 'city' => ['type' => 'string', 'description' => 'Población (si hay pedanía y municipio: «PEDANÍA (MUNICIPIO)»)'],
            'province' => ['type' => 'string'], 'phone' => ['type' => 'string', 'description' => '9 cifras, sin prefijo 34'],
            'email' => ['type' => 'string'],
            'shipping' => ['type' => 'string', 'description' => 'Dirección de envío completa en una línea SOLO si es distinta de la fiscal; si no, vacío'],
        ], 'required' => ['name', 'nif', 'address', 'postcode', 'city', 'province', 'phone', 'email', 'shipping']];
        $body = [
            'model' => self::model(), 'max_tokens' => 1500,
            'system' => 'Extraes datos de clientes de mensajes en español para darlos de alta en un programa de facturación. No inventes nada: si un dato no aparece, déjalo vacío. Si falta el código postal pero la población es inequívoca, puedes ponerlo. La provincia se deduce del código postal. Las líneas de WhatsApp empiezan con «[hora, fecha] teléfono:»; ese teléfono es el del cliente.',
            'tools' => [['name' => 'cliente', 'description' => 'Datos del cliente', 'input_schema' => $schema]],
            'tool_choice' => ['type' => 'auto'],
            'messages' => [['role' => 'user', 'content' => "Llama a la herramienta «cliente» con los datos de este texto:\n\n".mb_substr($text, 0, 4000)]],
        ];
        $res = Http::timeout(60)->connectTimeout(10)->withHeaders(['x-api-key' => $key, 'anthropic-version' => '2023-06-01', 'content-type' => 'application/json'])
            ->post('https://api.anthropic.com/v1/messages', $body);
        if (! $res->successful()) {
            throw new \RuntimeException(self::apiError($res->status(), (string) $res->body()));
        }
        $data = null;
        foreach ($res->json('content') ?? [] as $c) {
            if (($c['type'] ?? '') === 'tool_use') {
                $data = $c['input'] ?? null;
            }
        }
        if (! is_array($data)) {
            throw new \RuntimeException('La IA no ha devuelto los datos.');
        }
        self::usage((int) $res->json('usage.input_tokens'), (int) $res->json('usage.output_tokens'));

        return array_map(fn ($v) => is_string($v) ? trim($v) : '', $data);
    }
}
