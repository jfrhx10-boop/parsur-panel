<?php

namespace App\Http\Controllers;

use App\Models\Article;
use App\Models\FsSupplier;
use App\Models\PanelEntrada;
use App\Services\ArticleCategories;
use App\Services\EntryCreator;
use Illuminate\Http\Request;

/** Entradas de proveedor nuevas desde el panel: se eligen proveedor y líneas y se guardan en FactuSOL. */
class NewEntryController extends Controller
{
    public function pick(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $found = collect();
        if ($q !== '') {
            $n = ArticleCategories::normalize($q);
            $found = FsSupplier::query()->where(fn ($w) => $w->where('name', 'like', "%$q%")->orWhere('trade_name', 'like', "%$q%")->orWhere('nif', 'like', "%$q%")->orWhere('codpro', (int) $q ?: -1))
                ->orderBy('name')->limit(20)->get();
        }

        return view('newdoc.entry_pick', ['q' => $q, 'found' => $found, 'fac' => $request->query('tipo') === 'factura']);
    }

    public function form(Request $request, FsSupplier $supplier)
    {
        $mine = PanelEntrada::whereNull('removed_at')->orderByDesc('id')->limit(8)->get();

        return view('newdoc.entry', ['s' => $supplier, 'mine' => $mine, 'fac' => $request->query('tipo') === 'factura']);
    }

    /** Datos de un artículo para rellenar la línea (descripción y coste). */
    public function article(Request $request)
    {
        $a = QuotesController::findArticle(trim((string) $request->query('ref', '')));

        return response()->json($a ? ['art' => $a->codart, 'desc' => (string) $a->description, 'cost' => round((float) $a->cost, 4)] : null);
    }

    public function store(Request $request, FsSupplier $supplier)
    {
        $data = $request->validate([
            'their_no' => ['nullable', 'string', 'max:20'], 'date' => ['required', 'date'], 'tipo' => ['nullable', 'in:entrada,factura'], 'irpf' => ['nullable', 'numeric', 'min:0', 'max:25'], 'exento' => ['nullable'],
            'lines' => ['required', 'array', 'min:1'], 'lines.*.art' => ['nullable', 'string', 'max:120'], 'lines.*.desc' => ['nullable', 'string', 'max:255'],
            'lines.*.qty' => ['nullable', 'numeric'], 'lines.*.cost' => ['nullable', 'numeric'],
        ]);
        $items = [];
        foreach ($data['lines'] as $l) {
            $items[] = ['art' => trim((string) ($l['art'] ?? '')), 'desc' => trim((string) ($l['desc'] ?? '')), 'qty' => (float) ($l['qty'] ?? 0), 'cost' => (float) ($l['cost'] ?? 0)];
        }
        $created = [];
        try {
            // Referencias que aún no existen: se dan de alta en FactuSOL con el coste del albarán y el proveedor,
            // para que la entrada sume stock y el artículo quede listo para venderse.
            foreach ($items as $it) {
                $code = mb_strtoupper($it['art']);
                if ($code === '' || $code === 'PORTE' || Article::where('codart', $code)->exists()) {
                    continue;
                }
                if (\App\Services\ArticleCreator::pullOnce($code)) {
                    continue;
                }
                if (\App\Services\ArticleCreator::validCode($code) && preg_match('/\d/', $code) && $it['desc'] !== '' && $it['cost'] > 0) {
                    (new \App\Services\ArticleCreator)->create($code, $it['desc'], $it['cost'], (int) $supplier->codpro);
                    $created[] = $code;
                }
            }
            $fac = ($data['tipo'] ?? '') === 'factura';
            $r = (new EntryCreator)->create((int) $supplier->codpro, (string) ($data['their_no'] ?? ''), $data['date'], $items, $fac ? 'facturarec' : 'entrada', $fac ? (float) ($data['irpf'] ?? 0) : 0.0, $fac && $request->boolean('exento'));
        } catch (\Throwable $e) {
            return back()->withInput()->withErrors(['fs' => $e->getMessage()]);
        }

        $nuevos = $created ? ' Artículos nuevos dados de alta: '.implode(', ', $created).'.' : '';
        // Lo recibido se descuenta de los pedidos a este proveedor que lo esperaban (pendiente por línea y estado del pedido)
        try {
            $po = \App\Services\PurchaseOrders::match(array_map(fn ($i) => ['art' => mb_strtoupper($i['art']), 'qty' => (float) $i['qty']], $items), (int) $supplier->codpro);
            $codes = \App\Services\PurchaseOrders::receive($po['items']);
            if ($codes) {
                $nuevos .= ' Descontado de '.(count($codes) === 1 ? 'el pedido a proveedor ' : 'los pedidos a proveedor ').implode(', ', $codes).'.';
            }
        } catch (\Throwable $e) {
            $nuevos .= ' Ojo: no se ha podido descontar del pedido a proveedor ('.$e->getMessage().').';
        }

        return $fac
            ? redirect('/documentos/facturarec')->with('ok', "Factura recibida {$r['code']} creada en FactuSOL con {$r['lines']} líneas, total ".eur($r['total']).' con IVA.'.$nuevos)
            : redirect('/documentos/entrada')->with('ok', "Entrada {$r['code']} creada en FactuSOL con {$r['lines']} líneas, total ".eur($r['total']).' con IVA.'.$nuevos);
    }

    /** Pasa entradas pendientes de un proveedor a factura recibida (sin volver a sumar stock). */
    public function invoiceEntries(Request $request)
    {
        abort_unless(auth()->user()->canSeeSales(), 403);
        $data = $request->validate([
            'entradas' => ['required', 'array', 'min:1', 'max:60'], 'entradas.*' => ['required', 'regex:/^\d{4}-\d+$/'],
            'their_no' => ['required', 'string', 'max:20'], 'date' => ['required', 'date'],
        ], ['entradas.required' => 'Marca las entradas que van en la factura.', 'their_no.required' => 'Pon el nº de la factura del proveedor.']);
        $years = array_unique(array_map(fn ($v) => (int) explode('-', $v)[0], $data['entradas']));
        if (count($years) !== 1 || $years[0] !== (int) substr($data['date'], 0, 4)) {
            return back()->withErrors(['fs' => 'La fecha de la factura tiene que ser del mismo año que las entradas (FactuSOL lleva un fichero por año).'])->withInput();
        }
        try {
            $r = (new EntryCreator)->invoiceEntries(array_map(fn ($v) => (int) explode('-', $v)[1], $data['entradas']), $data['their_no'], substr($data['date'], 0, 10));
        } catch (\Throwable $e) {
            return back()->withErrors(['fs' => $e->getMessage()])->withInput();
        }

        return redirect('/documentos/facturarec')->with('ok', "Factura recibida {$r['code']} creada en FactuSOL con las entradas ".implode(', ', $r['entries'])." ({$r['lines']} líneas, total ".eur($r['total']).' con IVA). Las entradas quedan facturadas; el stock no se toca.');
    }

    /** Borra una factura recibida hecha desde entradas y deja esas entradas sin facturar. */
    public function undoInvoice(int $year, int $code)
    {
        abort_unless(auth()->user()->canSeeSales(), 403);
        try {
            $r = (new EntryCreator)->undoInvoice($year, $code);
        } catch (\Throwable $e) {
            return back()->withErrors(['fs' => $e->getMessage()]);
        }

        return back()->with('ok', "Factura recibida $code borrada de FactuSOL (".eur($r['total']).'). Las entradas '.implode(', ', $r['entries']).' vuelven a estar sin facturar.');
    }

    public function remove(PanelEntrada $pe)
    {
        try {
            (new EntryCreator)->remove($pe);
        } catch (\Throwable $e) {
            return back()->withErrors(['fs' => $e->getMessage()]);
        }

        return back()->with('ok', "Entrada {$pe->entry_code} quitada de FactuSOL.");
    }
}
