<?php

namespace App\Http\Controllers;

use App\Models\Article;
use App\Models\FsDoc;
use App\Models\FsSupplier;
use App\Models\Setting;
use App\Models\SupplierNote;
use App\Services\Activity;
use App\Services\AlbaranCreator;
use App\Services\ArrivalPlanner;
use App\Services\ArticleXrefs;
use App\Services\EntryCreator;
use App\Services\AiDocReader;
use App\Services\SupplierNoteAi;
use App\Services\SupplierNoteParser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Albaranes de proveedor: se sube el PDF o la foto, el panel lee las líneas, las cruza con los pedidos de clientes
 * que esperan esa mercancía y, si se quiere, crea la entrada en FactuSOL.
 */
class SupplierNotesController extends Controller
{
    public function index()
    {
        $notes = SupplierNote::with('user')->orderByDesc('id')->paginate(40);

        return view('supplier_notes.index', compact('notes'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            // Se acepta por extensión o por tipo: hay PDF que el servidor detecta como «octet-stream» y fotos .jfif/.heif del móvil
            'file' => ['required', 'file', 'max:15360', function ($attr, $f, $fail) {
                $ext = strtolower((string) $f->getClientOriginalExtension());
                $mime = strtolower((string) $f->getMimeType());
                $okExt = in_array($ext, ['pdf', 'jpg', 'jpeg', 'jfif', 'png', 'webp', 'heic', 'heif'], true);
                $okMime = $mime === 'application/pdf' || str_starts_with($mime, 'image/');
                if (! $okExt && ! $okMime) {
                    Activity::log('albaran_proveedor_rechazado', $f->getClientOriginalName().' · '.$mime);
                    $fail('Ese archivo ('.($ext !== '' ? '.'.$ext : $mime).') no es un PDF ni una foto. Sube el PDF del albarán o factura, o una foto JPG/PNG.');
                }
            }],
            'text' => ['nullable', 'string', 'max:400000'], 'how' => ['nullable', 'in:pdf,ocr,nada'], 'kind' => ['nullable', 'in:albaran,factura,auto'],
        ], [
            'file.required' => 'Elige primero el PDF o la foto.', 'file.file' => 'No ha llegado el archivo: vuelve a intentarlo.',
            'file.uploaded' => 'No se ha podido subir el archivo (¿pesa más de 15 MB?).', 'file.max' => 'El archivo pesa más de 15 MB.',
        ]);
        $f = $request->file('file');
        $path = $f->store('albaranes-proveedor/'.date('Y/m'), 'local');
        $note = self::makeNote($path, $f->getClientOriginalName(), $f->getMimeType(), (string) ($data['text'] ?? ''), $data['how'] ?? 'nada', $data['kind'] ?? 'auto', auth()->id());
        $lines = $note->linesArray();
        Activity::log('albaran_proveedor_subido', '#'.$note->id.' '.($note->supplier_name ?? '').' '.count($lines).' líneas');
        SupplierNoteAi::start($note); // lectura con IA después de responder; la pantalla se actualiza sola
        $msg = AiDocReader::enabled() ? 'Documento subido. La IA lo está leyendo: en unos segundos se rellenan las líneas.'
            : (count($lines) ? 'He leído '.count($lines).' líneas. Revísalas antes de validar.' : 'No he podido leer líneas de este documento: añádelas a mano (referencia y cantidad).');
        if ($request->wantsJson()) { // subida de varios documentos a la vez
            return response()->json(['id' => $note->id, 'supplier' => $note->supplier_name, 'their_no' => $note->their_no, 'kind' => $note->kind, 'lines' => count($lines)]);
        }

        return redirect('/albaranes-proveedor/'.$note->id)->with('ok', $msg);
    }

    /** Crea el documento subido: lee proveedor, número, fecha y líneas del texto (si lo hay). */
    public static function makeNote(string $path, string $fileName, ?string $mime, string $text, string $how, string $kind, ?int $userId): SupplierNote
    {
        $note = new SupplierNote(['file' => $path, 'file_name' => mb_substr($fileName, 0, 160), 'mime' => $mime, 'user_id' => $userId]);
        self::fill($note, $text, $how, $kind);

        return $note;
    }

    /** Rellena (o vuelve a rellenar) un documento a partir del texto leído del PDF o la foto. */
    public static function fill(SupplierNote $note, string $text, string $how, string $kind = 'auto'): void
    {
        $kind = $kind === 'auto' ? SupplierNoteParser::kind($text) : $kind;
        $parsed = SupplierNoteParser::parse($text, self::resolver(), $kind);
        [$codpro, $name] = self::detectSupplier($text, $parsed['nifs']);
        $lines = [];
        foreach ($parsed['lines'] as $l) {
            $lines[] = self::line($l['ref'], $l['desc'], $l['qty'], $l['cost'], $l['art'], $l['doubt'], $l['ref'], $codpro);
        }
        $note->fill([
            'codpro' => $codpro ?? $note->codpro, 'supplier_name' => $name ?? $note->supplier_name, 'their_no' => $parsed['their_no'],
            'date' => $parsed['date'] ?? now('Europe/Madrid')->toDateString(), 'how' => $how, 'text' => $text,
            'lines' => json_encode($lines, JSON_UNESCAPED_UNICODE), 'kind' => $kind,
        ])->save();
    }

    /** Documento llegado por correo (sin leer todavía): el navegador lo lee y manda aquí el texto. */
    public function reread(Request $request, SupplierNote $note)
    {
        $d = $request->validate(['text' => ['nullable', 'string', 'max:400000'], 'how' => ['required', 'in:pdf,ocr,nada']]);
        if ($note->entry_code || $note->how !== 'correo') {
            return response()->json(['skipped' => true]);
        }
        self::fill($note, (string) ($d['text'] ?? ''), $d['how']);
        Activity::log('albaran_proveedor_leido', '#'.$note->id.' '.($note->supplier_name ?? '').' '.count($note->linesArray()).' líneas (llegó por correo)');

        return response()->json(['id' => $note->id, 'supplier' => $note->supplier_name, 'their_no' => $note->their_no, 'lines' => count($note->linesArray())]);
    }

    /** Volver a leer el documento con la IA (botón de la ficha). */
    public function aiRead(SupplierNote $note)
    {
        if ($note->entry_code) {
            return back()->withErrors(['fs' => 'Ya está metido en FactuSOL: deshazlo antes de volver a leerlo.']);
        }
        if (! AiDocReader::enabled()) {
            return back()->withErrors(['fs' => 'La lectura con IA no está activada (Ajustes → Lectura con IA).']);
        }
        SupplierNoteAi::start($note);

        return back()->with('ok', 'La IA está leyendo el documento: la pantalla se actualiza sola al terminar.');
    }

    /** Estado de la lectura con IA (la ficha lo consulta mientras lee). */
    public function aiStatus(SupplierNote $note)
    {
        $ai = $note->aiArray();

        return response()->json(['status' => $ai['status'] ?? null, 'error' => $ai['error'] ?? null]);
    }

    public function show(SupplierNote $note)
    {
        $lines = $note->linesArray();
        $plan = ArrivalPlanner::plan(array_map(fn ($l) => ['ref' => $l['art'] ?: $l['ref'], 'qty' => (float) $l['qty']], $lines));
        $dup = $note->codpro && $note->their_no
            ? FsDoc::whereIn('type', ['entrada', 'facturarec'])->where('codpro', $note->codpro)->where('ext_ref', $note->their_no)->when($note->entry_code, fn ($q) => $q->where('code', '<>', $note->entry_code))->first()
            : null;
        $suppliers = FsSupplier::orderBy('name')->get(['codpro', 'name', 'trade_name']);
        $po = \App\Services\PurchaseOrders::match(array_map(fn ($l) => ['art' => $l['art'], 'qty' => (float) $l['qty']], $lines), $note->codpro ? (int) $note->codpro : null);

        // Lo que dice el propio documento, para cuadrar
        $docTotals = SupplierNoteParser::totals((string) $note->text);
        // ¿Viene directo a un cliente? (la dirección de entrega del documento es la de un cliente que lo espera)
        $direct = [];
        $up = mb_strtoupper((string) $note->text);
        foreach ($plan as $p) {
            foreach ($p['alloc'] ?? [] as $a) {
                $name = mb_strtoupper(trim((string) $a['customer']));
                $short = trim(preg_replace('/\b(S\.?L\.?U?|S\.?A\.?U?|S\.?C\.?|C\.?B\.?)\b\.?/u', '', $name));
                if ($short !== '' && mb_strlen($short) >= 6 && str_contains($up, $short)) {
                    $direct[$a['doc']->id] = $a['customer'];
                }
            }
        }

        $checks = SupplierNoteAi::checks($note, $lines, $dup);
        $ship = SupplierNoteAi::direct($note);
        if ($ship) {
            foreach ($ship['orders'] as $o) {
                $direct[$o->id] ??= $o->customer_name;
            }
        }
        $ai = $note->aiArray();
        $aiOn = AiDocReader::enabled();

        return view('supplier_notes.show', compact('note', 'lines', 'plan', 'dup', 'suppliers', 'po', 'docTotals', 'direct', 'checks', 'ship', 'ai', 'aiOn'));
    }

    public function file(SupplierNote $note)
    {
        abort_unless(Storage::disk('local')->exists($note->file), 404);
        $raw = Storage::disk('local')->get($note->file);
        // Algunos PDF (BYG) traen bytes basura antes de «%PDF»: se quitan para que el navegador lo muestre.
        $at = strpos(substr($raw, 0, 1024), '%PDF');
        if ($at !== false || str_ends_with(strtolower($note->file), '.pdf')) {
            return response($at ? substr($raw, $at) : $raw, 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.addslashes($note->file_name ?: 'documento.pdf').'"', 'X-Panel-Frame' => 'self']);
        }

        return Storage::disk('local')->response($note->file, null, ['X-Panel-Frame' => 'self', 'Content-Disposition' => 'inline']);
    }

    /** Guarda lo corregido y, según el botón, valida la llegada y/o crea la entrada en FactuSOL. */
    public function update(Request $request, SupplierNote $note)
    {
        $data = $request->validate([
            'codpro' => ['nullable', 'integer'], 'their_no' => ['nullable', 'string', 'max:20'], 'date' => ['nullable', 'date'],
            'lines' => ['nullable', 'array', 'max:300'], 'lines.*.ref' => ['nullable', 'string', 'max:80'], 'lines.*.desc' => ['nullable', 'string', 'max:100'],
            'lines.*.qty' => ['nullable', 'string', 'max:20'], 'lines.*.cost' => ['nullable', 'string', 'max:20'], 'lines.*.sref' => ['nullable', 'string', 'max:80'],
            'do' => ['nullable', 'in:guardar,validar'], 'recibir' => ['nullable'], 'entrada' => ['nullable'], 'albaranes' => ['nullable'], 'forzar' => ['nullable'], 'descontar' => ['nullable'], 'coste' => ['nullable'], 'revisado' => ['nullable'],
        ]);
        $sales = auth()->user()->canSeeSales();
        $old = collect($note->linesArray())->keyBy(fn ($l) => ArticleXrefs::normalize((string) $l['ref']));
        $sup = ! empty($data['codpro']) ? FsSupplier::where('codpro', (int) $data['codpro'])->first() : null;
        $lines = [];
        foreach ($data['lines'] ?? [] as $l) {
            $ref = trim((string) ($l['ref'] ?? ''));
            $desc = trim((string) ($l['desc'] ?? ''));
            $qty = parse_num((string) ($l['qty'] ?? '')) ?? 0;
            if ($ref === '' && $desc === '') {
                continue;
            }
            $prev = $old[ArticleXrefs::normalize($ref)] ?? null;
            // quien no ve costes no los manda: se conserva el que hubiera
            $cost = $sales ? parse_num((string) ($l['cost'] ?? '')) : ($prev['cost'] ?? null);
            $sref = trim((string) ($l['sref'] ?? '')) ?: $ref;
            $line = self::line($ref, $desc, $qty, $cost, null, false, $sref, $sup ? (int) $sup->codpro : null);
            // Se aprende «su referencia → nuestro artículo» para la próxima vez que llegue de este proveedor
            SupplierNoteAi::learn($sup ? (int) $sup->codpro : null, $sref, $line['art']);
            $lines[] = $line;
        }
        $ai = $note->aiArray();
        if (($ai['status'] ?? '') === 'pending') {
            $ai['status'] = 'edited'; // la lectura en curso ya no pisa lo corregido a mano
        }
        $note->update([
            'ai' => $ai ? json_encode($ai, JSON_UNESCAPED_UNICODE) : $note->ai,
            'codpro' => $sup?->codpro, 'supplier_name' => $sup ? $sup->displayName() : $note->supplier_name,
            'their_no' => mb_strtoupper(trim((string) ($data['their_no'] ?? ''))) ?: null, 'date' => $data['date'] ?? $note->date,
            'lines' => json_encode($lines, JSON_UNESCAPED_UNICODE),
        ]);
        if (($data['do'] ?? 'guardar') !== 'validar') {
            return back()->with('ok', 'Guardado. El cruce con los pedidos está recalculado.');
        }

        $msg = [];
        $err = [];
        // 0) No se mete en FactuSOL nada que no cuadre sin que alguien lo haya revisado
        if ($request->boolean('entrada') && $sales && ! $note->entry_code && ! $request->boolean('revisado')) {
            $note->refresh();
            $bad = array_filter(SupplierNoteAi::checks($note, $note->linesArray(), null), fn ($c) => $c['level'] === 'bad');
            if ($bad) {
                return back()->withErrors(['fs' => 'No lo meto en FactuSOL todavía: '.implode(' · ', array_column($bad, 'msg')).' Corrígelo o marca «He revisado los avisos».']);
            }
        }
        // 1) Entrada en FactuSOL
        if ($request->boolean('entrada') && $sales && ! $note->entry_code) {
            try {
                if (! $note->codpro) {
                    throw new \RuntimeException('Elige el proveedor para crearla en FactuSOL.');
                }
                if (! $request->boolean('forzar') && $note->their_no && ($d = FsDoc::whereIn('type', ['entrada', 'facturarec'])->where('codpro', $note->codpro)->where('ext_ref', $note->their_no)->first())) {
                    throw new \RuntimeException('Ya hay en FactuSOL un documento de este proveedor con el nº '.$note->their_no.' ('.$d->typeLabel().' '.$d->year.'/'.$d->code.'). Si aun así quieres crearla, marca «crear aunque esté repetido».');
                }
                // Con artículo de nuestro catálogo, va nuestra descripción (no la del proveedor)
                $ours = Article::whereIn('codart', array_filter(array_column($lines, 'art')))->pluck('description', 'codart');
                $items = array_map(fn ($l) => [
                    'art' => (string) ($l['art'] ?? ''), 'desc' => $l['art'] ? (trim((string) ($ours[$l['art']] ?? '')) ?: ($l['desc'] ?: (string) $l['art'])) : trim($l['ref'].' '.$l['desc']),
                    'qty' => (float) $l['qty'], 'cost' => (float) ($l['cost'] ?? 0),
                ], $lines);
                $r = (new EntryCreator)->create((int) $note->codpro, (string) $note->their_no, $note->date->toDateString(), $items, $note->kind === 'factura' ? 'facturarec' : 'entrada');
                $note->update(['entry_year' => $r['year'], 'entry_code' => $r['code']]);
                $msg[] = "{$r['name']} {$r['code']} creada en FactuSOL ({$r['lines']} líneas, ".eur($r['total']).' con IVA).';
                // Lo recibido se descuenta de los pedidos hechos a este proveedor
                if ($request->boolean('descontar')) {
                    try {
                        $po = \App\Services\PurchaseOrders::match(array_map(fn ($l) => ['art' => $l['art'], 'qty' => (float) $l['qty']], $lines), (int) $note->codpro);
                        $codes = \App\Services\PurchaseOrders::receive($po['items']);
                        if ($codes) {
                            $msg[] = 'Descontado de '.(count($codes) === 1 ? 'el pedido a proveedor ' : 'los pedidos a proveedor ').implode(', ', $codes).'.';
                        }
                    } catch (\Throwable $e) {
                        $err[] = 'Pedido a proveedor: '.$e->getMessage();
                    }
                }
            } catch (\Throwable $e) {
                $err[] = 'Entrada: '.$e->getMessage();
            }
        }
        // 1b) Coste nuevo en la ficha del artículo, con las tarifas recalculadas (se hace siempre que cambie el coste)
        if ($request->boolean('coste') && $sales) {
            $done = [];
            foreach ($lines as $l) {
                if (! $l['art'] || $l['cost'] === null || (float) $l['cost'] <= 0 || isset($done[$l['art']]) || strtoupper((string) $l['art']) === 'PORTE') {
                    continue;
                }
                $cur = (float) (Article::where('codart', $l['art'])->value('cost') ?? 0);
                if (abs($cur - (float) $l['cost']) < 0.005) {
                    continue;
                }
                try {
                    (new \App\Services\PriceEditor)->setCost($l['art'], (float) $l['cost'], true); // coste nuevo y PVP de las tarifas recalculados
                    $done[$l['art']] = eur($cur).' → '.eur((float) $l['cost']);
                } catch (\Throwable $e) {
                    $err[] = 'Coste de '.$l['art'].': '.$e->getMessage();
                }
            }
            if ($done) {
                $msg[] = 'Coste actualizado en la ficha: '.implode(', ', array_map(fn ($a, $t) => "$a ($t)", array_keys($done), $done)).'.';
            }
        }
        // 2) Llegada en los pedidos de clientes
        if ($request->boolean('recibir') && ! $note->received_at) {
            $plan = ArrivalPlanner::plan(array_map(fn ($l) => ['ref' => $l['art'] ?: $l['ref'], 'qty' => (float) $l['qty']], $lines));
            $docs = ArrivalPlanner::apply($plan);
            $note->update(['received_at' => now()]);
            $msg[] = $docs ? 'Recepción registrada en '.count($docs).' pedido(s): '.implode(', ', array_map(fn ($d) => $d->code, $docs)).'.' : 'Ningún pedido abierto esperaba esta mercancía (va a stock).';
            if ($request->boolean('albaranes') && $sales) {
                foreach ($docs as $d) {
                    try {
                        $r = (new AlbaranCreator)->create(FsDoc::with('lines')->find($d->id));
                        $msg[] = "Albarán {$r['code']} (pedido {$d->code}).";
                    } catch (\Throwable $e) {
                        $err[] = "Pedido {$d->code}: ".$e->getMessage();
                    }
                }
            }
        }
        Activity::log('albaran_proveedor_validado', '#'.$note->id.' '.implode(' ', $msg));
        $back = back()->with('ok', $msg ? implode(' ', $msg) : 'Guardado.');

        return $err ? $back->withErrors(['fs' => implode(' · ', $err)]) : $back;
    }

    /** Deshace la entrada que se creó en FactuSOL desde este albarán. */
    public function removeEntry(SupplierNote $note)
    {
        abort_unless(auth()->user()->canSeeSales(), 403);
        $pe = $note->entry_code ? \App\Models\PanelEntrada::where('year', $note->entry_year)->where('entry_code', $note->entry_code)->where('kind', $note->kind === 'factura' ? 'facturarec' : 'entrada')->whereNull('removed_at')->first() : null;
        if (! $pe) {
            return back()->withErrors(['fs' => 'Esta entrada no consta como creada desde el panel; quítala en FactuSOL.']);
        }
        try {
            (new EntryCreator)->remove($pe);
        } catch (\Throwable $e) {
            return back()->withErrors(['fs' => $e->getMessage()]);
        }

        return back()->with('ok', ($note->kind === 'factura' ? 'Factura recibida' : 'Entrada')." {$pe->entry_code} quitada de FactuSOL. Puedes corregir las líneas y volver a crearla.");
    }

    public function destroy(SupplierNote $note)
    {
        abort_unless(auth()->user()->canSeeSales() || $note->user_id === auth()->id(), 403);
        Storage::disk('local')->delete($note->file);
        $extra = $note->entry_code ? ' Lo creado en FactuSOL ('.$note->docLabel().' '.$note->entry_code.') sigue allí: si también quieres quitarlo, usa antes «Deshacer».' : '';
        $note->delete();

        return redirect('/albaranes-proveedor')->with('ok', 'Documento subido borrado del panel.'.$extra);
    }

    /** Línea normalizada: busca el artículo (aprendido de este proveedor o del catálogo) y completa descripción y coste. */
    public static function line(string $ref, string $desc, float $qty, ?float $cost, ?string $art, bool $doubt, ?string $sref = null, ?int $codpro = null): array
    {
        if (! $art && $ref !== '' && $codpro) {
            $art = SupplierNoteAi::learned($codpro, [ArticleXrefs::normalize($ref)])[ArticleXrefs::normalize($ref)] ?? null;
        }
        $a = $art ? (Article::where('codart', $art)->first() ?? ($art === 'PORTE' ? null : QuotesController::findArticle($art))) : ($ref !== '' ? QuotesController::findArticle($ref) : null);

        return [
            'ref' => $ref, 'sref' => $sref ?? $ref, 'art' => $a?->codart, 'desc' => $desc !== '' ? $desc : (string) ($a?->description ?? ''),
            'qty' => round($qty, 4), 'cost' => $cost !== null ? round($cost, 4) : ($a ? round((float) $a->cost, 4) : null),
            'cat_cost' => $a ? round((float) $a->cost, 4) : null, 'doubt' => $doubt,
        ];
    }

    /** Resuelve de una vez qué palabras del documento son referencias del catálogo (directas o equivalencias). */
    public static function resolver(): callable
    {
        return function (array $norms): array {
            $want = array_flip($norms);
            $out = [];
            foreach (Article::pluck('codart') as $c) {
                $n = ArticleXrefs::normalize($c);
                if (isset($want[$n])) {
                    $out[$n] = $c;
                }
                if (preg_match('/^(.+?)KM$/i', $c, $m) && isset($want[$k = ArticleXrefs::normalize($m[1])]) && ! isset($out[$k])) {
                    $out[$k] = $c;
                }
            }
            // Equivalencias: solo para palabras con letras y cifras de cierta longitud (evita falsos positivos con números sueltos)
            $rest = array_values(array_filter($norms, fn ($n) => ! isset($out[$n]) && mb_strlen($n) >= 5 && preg_match('/[A-Z]/', $n) && preg_match('/\d/', $n)));
            foreach (array_chunk($rest, 400) as $chunk) {
                foreach (DB::table('article_xrefs')->whereIn('norm', $chunk)->get(['norm', 'codart', 'match_codart']) as $x) {
                    $out[$x->norm] ??= $x->match_codart ?: $x->codart;
                }
            }

            return $out;
        };
    }

    /** @return array{0:?int,1:?string} proveedor por NIF del documento o, si no, por nombre */
    public static function detectSupplier(string $text, array $nifs): array
    {
        $emp = json_decode((string) Setting::get('emp_json'), true) ?: [];
        $own = preg_replace('/[^A-Z0-9]/', '', mb_strtoupper((string) ($emp['NIFEMP'] ?? $emp['nif'] ?? '')));
        $nifs = array_values(array_filter($nifs, fn ($n) => $n !== $own));
        $upper = mb_strtoupper($text);
        $best = null;
        $bestLen = 0;
        foreach (FsSupplier::get(['codpro', 'name', 'trade_name', 'nif']) as $s) {
            $nif = preg_replace('/[^A-Z0-9]/', '', mb_strtoupper((string) $s->nif));
            if ($nif !== '' && $nif !== $own && in_array($nif, $nifs, true)) {
                return [(int) $s->codpro, $s->displayName()];
            }
            foreach ([$s->name, $s->trade_name] as $nm) {
                $nm = trim(mb_strtoupper((string) $nm));
                if (mb_strlen($nm) >= 6 && mb_strlen($nm) > $bestLen && str_contains($upper, $nm)) {
                    $best = $s;
                    $bestLen = mb_strlen($nm);
                }
            }
        }

        return $best ? [(int) $best->codpro, $best->displayName()] : [null, null];
    }
}
