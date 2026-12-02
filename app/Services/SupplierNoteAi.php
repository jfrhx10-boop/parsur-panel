<?php

namespace App\Services;

use App\Http\Controllers\SupplierNotesController;
use App\Models\Article;
use App\Models\FsDoc;
use App\Models\SupplierNote;
use Illuminate\Support\Facades\DB;

/**
 * Orquesta la lectura con IA de un documento de proveedor y todo lo que va alrededor:
 * - pasar lo leído a las líneas del panel (con el artículo de nuestro catálogo),
 * - aprender las referencias de cada proveedor cuando se corrigen,
 * - las comprobaciones que impiden meter en FactuSOL algo que no cuadra,
 * - detectar el envío directo a un cliente y su pedido.
 */
class SupplierNoteAi
{
    /** Lanza la lectura después de responder al navegador (la pantalla se actualiza sola al terminar). */
    public static function start(SupplierNote $note): void
    {
        if (! AiDocReader::enabled() || $note->entry_code) {
            return;
        }
        $meta = $note->aiArray();
        $meta['status'] = 'pending';
        $meta['started'] = now()->toIso8601String();
        unset($meta['error']);
        $note->update(['ai' => json_encode($meta, JSON_UNESCAPED_UNICODE)]);
        $id = $note->id;
        AfterResponse::run(fn () => self::run($id));
    }

    public static function run(int $id): void
    {
        $note = SupplierNote::find($id);
        if (! $note || $note->entry_code) {
            return;
        }
        try {
            $data = AiDocReader::read($note->file, $note->mime);
        } catch (\Throwable $e) {
            $note->refresh();
            $meta = $note->aiArray();
            $meta['status'] = 'error';
            $meta['error'] = mb_substr($e->getMessage(), 0, 300);
            $note->update(['ai' => json_encode($meta, JSON_UNESCAPED_UNICODE)]);
            Activity::log('albaran_proveedor_ia_error', '#'.$id.' '.$e->getMessage(), $note->user_id);

            return;
        }
        $note->refresh();
        // Si mientras tanto alguien ha corregido o validado el documento, no se pisa su trabajo
        if (($note->aiArray()['status'] ?? '') !== 'pending' || $note->entry_code || $note->received_at) {
            $meta = $note->aiArray();
            $meta['late'] = $data;
            $note->update(['ai' => json_encode($meta, JSON_UNESCAPED_UNICODE)]);

            return;
        }
        self::apply($note, $data);
        Activity::log('albaran_proveedor_ia', '#'.$id.' '.($note->supplier_name ?? '').' '.$note->their_no.' · '.count($note->linesArray()).' líneas', $note->user_id);
    }

    /** Pasa lo leído por la IA al documento del panel. */
    public static function apply(SupplierNote $note, array $d): void
    {
        $text = (string) $note->text;
        $nifs = array_values(array_filter([preg_replace('/[^A-Z0-9]/', '', mb_strtoupper((string) ($d['supplier_nif'] ?? '')))]));
        [$codpro, $name] = SupplierNotesController::detectSupplier(trim(($d['supplier_name'] ?? '')."\n".$text), $nifs);
        $codpro ??= $note->codpro ? (int) $note->codpro : null;

        $lines = self::lines($d, $codpro);
        $kind = match ($d['doc_type'] ?? 'albaran') {
            'factura' => 'factura',
            'abono' => preg_match('/FACTURA/iu', (string) ($d['number'] ?? '').' '.mb_substr($text, 0, 1500)) ? 'factura' : 'albaran',
            default => 'albaran',
        };
        $date = (string) ($d['date'] ?? '');
        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4)) ? $date : null;

        $meta = $d;
        unset($meta['lines']);
        $meta['ai_lines'] = $d['lines'] ?? [];
        $meta['status'] = 'done';
        $meta['at'] = now()->toIso8601String();

        $note->fill([
            'codpro' => $codpro, 'supplier_name' => $name ?? ($d['supplier_name'] ?? null) ?? $note->supplier_name,
            'their_no' => mb_substr(mb_strtoupper(trim((string) ($d['number'] ?? ''))), 0, 20) ?: $note->their_no,
            'date' => $date ?? $note->date ?? now('Europe/Madrid')->toDateString(),
            'kind' => $kind, 'how' => 'ia',
            'lines' => json_encode($lines, JSON_UNESCAPED_UNICODE),
            'ai' => json_encode($meta, JSON_UNESCAPED_UNICODE),
        ])->save();
    }

    /** Líneas del panel a partir de las de la IA. */
    public static function lines(array $d, ?int $codpro): array
    {
        $out = [];
        $refs = [];
        foreach ($d['lines'] ?? [] as $l) {
            if (($l['type'] ?? 'item') === 'item' && trim((string) ($l['ref'] ?? '')) !== '') {
                $refs[] = ArticleXrefs::normalize((string) $l['ref']);
            }
        }
        $learned = self::learned($codpro, $refs);
        $catalog = $refs ? SupplierNotesController::resolver()($refs) : [];
        $hasPorte = false;
        foreach ($d['lines'] ?? [] as $l) {
            $type = $l['type'] ?? 'item';
            $qty = (float) ($l['qty'] ?? 0);
            $price = isset($l['unit_price']) && $l['unit_price'] !== null ? (float) $l['unit_price'] : null;
            $net = isset($l['net_total']) && $l['net_total'] !== null ? (float) $l['net_total'] : null;
            $d1 = (float) ($l['discount_pct'] ?? 0);
            $d2 = (float) ($l['discount2_pct'] ?? 0);
            $ref = trim((string) ($l['ref'] ?? ''));
            $desc = trim((string) ($l['description'] ?? ''));

            if ($type === 'shipping') {
                $amount = $net ?? ($price !== null ? $price * ($qty ?: 1) : 0);
                if ($amount > 0.004) {
                    $out[] = SupplierNotesController::line('PORTE', 'Portes', 1, round($amount, 4), 'PORTE', false);
                    $hasPorte = true;
                }

                continue;
            }
            if ($type === 'discount') {
                $amount = $net ?? ($price !== null ? $price * ($qty ?: 1) : 0);
                if (abs($amount) > 0.004) {
                    $out[] = SupplierNotesController::line($ref !== '' ? $ref : 'DTO', $desc !== '' ? $desc : 'Descuento', 1, -abs(round($amount, 4)), null, false);
                }

                continue;
            }
            if ($qty == 0.0) {
                $qty = 1.0;
            }
            // Coste unitario neto: del importe de la línea si lo hay (es lo que se paga); si no, del precio y los descuentos
            $fromPrice = $price !== null ? $price * (1 - $d1 / 100) * (1 - $d2 / 100) : null;
            $cost = $net !== null ? $net / $qty : $fromPrice;
            $doubt = false;
            if ($net !== null && $fromPrice !== null && abs($fromPrice * $qty - $net) > max(0.02, abs($net) * 0.005)) {
                $doubt = true; // cantidad × precio − dto no da el importe impreso
            }
            $norm = ArticleXrefs::normalize($ref);
            $art = $learned[$norm] ?? $catalog[$norm] ?? null;
            $line = SupplierNotesController::line($ref, $desc, $qty, $cost !== null ? round($cost, 4) : null, $art, $doubt, $ref, $codpro);
            if ($type === 'fee' && ! $line['art']) {
                $line['fee'] = true;
            }
            $out[] = $line;
        }
        $ship = (float) ($d['shipping_cost'] ?? 0);
        if (! $hasPorte && $ship > 0.004) {
            $out[] = SupplierNotesController::line('PORTE', 'Portes', 1, round($ship, 4), 'PORTE', false);
        }

        return $out;
    }

    /** Referencias aprendidas de este proveedor: [normalizada => CODART]. */
    public static function learned(?int $codpro, array $norms): array
    {
        if (! $codpro || ! $norms) {
            return [];
        }

        return DB::table('supplier_refs')->where('codpro', $codpro)->whereIn('norm', array_values(array_unique($norms)))->pluck('codart', 'norm')->all();
    }

    /** Aprende «su referencia → nuestro artículo» cuando se corrige o se confirma al validar. */
    public static function learn(?int $codpro, ?string $sref, ?string $art): void
    {
        $sref = trim((string) $sref);
        $art = trim((string) $art);
        if (! $codpro || $sref === '' || $art === '' || strtoupper($art) === 'PORTE') {
            return;
        }
        $norm = ArticleXrefs::normalize($sref);
        if ($norm === ArticleXrefs::normalize($art) || mb_strlen($norm) > 80) {
            return;
        }
        $row = DB::table('supplier_refs')->where('codpro', $codpro)->where('norm', $norm)->first();
        if ($row) {
            DB::table('supplier_refs')->where('id', $row->id)->update(['codart' => $art, 'hits' => $row->codart === $art ? $row->hits + 1 : 1, 'updated_at' => now()]);
        } else {
            DB::table('supplier_refs')->insert(['codpro' => $codpro, 'norm' => $norm, 'ref' => mb_substr($sref, 0, 80), 'codart' => $art, 'hits' => 1, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /**
     * Comprobaciones antes de meterlo en FactuSOL.
     *
     * @return array<int,array{level:string,msg:string}> level: ok | warn | bad
     */
    public static function checks(SupplierNote $note, array $lines, ?FsDoc $dup): array
    {
        $c = [];
        $ai = $note->aiArray();
        $done = ($ai['status'] ?? '') === 'done';
        $docTotals = SupplierNoteParser::totals((string) $note->text);
        $base = $done && isset($ai['base']) && $ai['base'] !== null ? (float) $ai['base'] : $docTotals['base'];
        $total = $done && isset($ai['total']) && $ai['total'] !== null ? (float) $ai['total'] : $docTotals['total'];
        $vat = $done && isset($ai['vat_amount']) && $ai['vat_amount'] !== null ? (float) $ai['vat_amount'] : null;

        if (! $note->codpro) {
            $c[] = ['level' => 'bad', 'msg' => 'Proveedor sin identificar: elígelo arriba.'];
        }
        if (! $note->their_no) {
            $c[] = ['level' => 'bad', 'msg' => 'Falta el nº de '.($note->isInvoice() ? 'factura' : 'albarán').' del proveedor.'];
        }
        if ($dup) {
            $c[] = ['level' => 'bad', 'msg' => 'Ya está en FactuSOL: '.mb_strtolower($dup->typeLabel()).' '.$dup->year.'/'.$dup->code.' con el mismo nº.'];
        }
        if (! $lines) {
            $c[] = ['level' => 'bad', 'msg' => 'No hay líneas.'];
        }
        $sum = 0.0;
        $noCost = 0;
        foreach ($lines as $l) {
            if ($l['cost'] === null) {
                $noCost++;
            }
            $sum += round((float) $l['qty'] * (float) ($l['cost'] ?? 0), 2);
        }
        $sum = round($sum, 2);
        if ($noCost) {
            $c[] = ['level' => 'bad', 'msg' => "$noCost línea(s) sin coste."];
        }
        if ($base !== null) {
            $diff = round($base - $sum, 2);
            $c[] = abs($diff) < 0.03
                ? ['level' => 'ok', 'msg' => 'La suma de las líneas ('.eur($sum).') cuadra con la base del documento.']
                : ['level' => 'bad', 'msg' => 'La suma de las líneas ('.eur($sum).') no cuadra con la base del documento ('.eur($base).'): diferencia '.eur($diff).'. Falta o sobra alguna línea, un porte o un descuento.'];
        } else {
            $c[] = ['level' => 'warn', 'msg' => 'El documento no trae base imponible: compara la suma ('.eur($sum).') con el original.'];
        }
        if ($base !== null && $total !== null) {
            $v = $vat ?? round($total - $base, 2);
            if (abs($base + $v - $total) > 0.03) {
                $c[] = ['level' => 'warn', 'msg' => 'En el propio documento base + IVA no da el total ('.eur($base).' + '.eur($v).' ≠ '.eur($total).').'];
            } elseif (abs($base) > 1 && abs($v / $base * 100 - 21) > 0.6) {
                $c[] = ['level' => 'warn', 'msg' => 'El IVA del documento es del '.number_format($v / $base * 100, 1, ',', '').' % (no el 21 %): revisa recargo de equivalencia o IVA especial.'];
            }
        }
        $doubt = count(array_filter($lines, fn ($l) => ! empty($l['doubt'])));
        if ($doubt) {
            $c[] = ['level' => 'warn', 'msg' => "$doubt línea(s) donde cantidad × precio − descuento no da el importe impreso: compruébalas."];
        }
        $new = count(array_filter($lines, fn ($l) => ! $l['art']));
        if ($new) {
            $c[] = ['level' => 'warn', 'msg' => "$new línea(s) sin artículo de nuestro catálogo: pon nuestra referencia si la tenemos (se recordará para este proveedor) o se meterán como texto."];
        }
        foreach ($lines as $l) {
            if ($l['art'] && $l['cat_cost'] !== null && (float) $l['cat_cost'] > 0 && $l['cost'] !== null && (float) $l['cost'] > 0) {
                $pct = ((float) $l['cost'] / (float) $l['cat_cost'] - 1) * 100;
                if (abs($pct) >= 25) {
                    $c[] = ['level' => 'warn', 'msg' => $l['art'].': coste '.eur($l['cost']).' frente a '.eur($l['cat_cost']).' de la ficha ('.($pct > 0 ? '+' : '').number_format($pct, 0, ',', '.').' %). ¿Unidades o caja?'];
                }
            }
        }
        if ($note->date) {
            $days = $note->date->diffInDays(now(), false);
            if ($days < -1) {
                $c[] = ['level' => 'warn', 'msg' => 'La fecha es futura ('.$note->date->format('d/m/Y').').'];
            } elseif ($days > 90) {
                $c[] = ['level' => 'warn', 'msg' => 'Documento de hace más de 3 meses ('.$note->date->format('d/m/Y').').'];
            }
        }
        foreach ((array) ($ai['read_issues'] ?? []) as $i) {
            if (trim((string) $i) !== '') {
                $c[] = ['level' => 'warn', 'msg' => 'La IA avisa: '.$i];
            }
        }

        return $c;
    }

    /** Envío directo: cliente y pedidos abiertos que coinciden con la dirección de entrega del documento. */
    public static function direct(SupplierNote $note): ?array
    {
        $st = $note->aiArray()['ship_to'] ?? null;
        if (! is_array($st) || trim((string) ($st['name'] ?? '')) === '') {
            return null;
        }
        $name = mb_strtoupper(trim((string) $st['name']));
        if (str_contains($name, 'PARSUR')) {
            return null;
        }
        $short = trim(preg_replace('/\b(S\.?L\.?U?|S\.?A\.?U?|S\.?C\.?|C\.?B\.?|SOCIEDAD LIMITADA)\b\.?/u', '', $name));
        $words = array_values(array_filter(preg_split('/[\s,.\-]+/u', $short), fn ($w) => mb_strlen($w) >= 4 && ! in_array($w, ['CONSTRUCCIONES', 'CIMENTACIONES', 'EXCAVACIONES', 'TRANSPORTES', 'HERMANOS', 'MAQUINARIA', 'SERVICIOS'], true)));
        $key = $words[0] ?? $short;
        $cp = preg_replace('/\D/', '', (string) ($st['postcode'] ?? ''));
        $docs = collect();
        if (mb_strlen($key) >= 4) {
            $docs = FsDoc::with('lines')->where('type', 'pedido')->where('status', 0)->where('date', '>=', now()->subDays(120)->toDateString())
                ->where(function ($q) use ($key, $cp) {
                    $q->where('customer_name', 'like', '%'.$key.'%')
                        ->orWhereHas('lines', fn ($l) => $l->where('description', 'like', '%'.$key.'%'));
                    if (strlen($cp) === 5) {
                        $q->orWhereHas('lines', fn ($l) => $l->where('description', 'like', '%'.$cp.'%'));
                    }
                })->orderByDesc('date')->limit(5)->get();
        }

        return ['ship_to' => $st, 'orders' => $docs];
    }
}
