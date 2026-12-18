<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\CustomerNote;
use App\Models\Machine;
use App\Models\SupplierReference;
use App\Services\PartsParser;
use App\Services\Activity;
use App\Services\WooClient;
use Illuminate\Http\Request;

class CustomersController extends Controller
{
    /** Sugerencias de clientes al teclear nombre, NIF, teléfono o número de cliente. */
    public function suggest(Request $request)
    {
        $q = trim((string) $request->query('q'));
        if ($q === '' || (mb_strlen($q) < 2 && ! ctype_digit($q))) {
            return response()->json([]);
        }
        $n = \App\Services\ArticleCategories::normalize($q);
        $cod = ctype_digit($q) ? (int) $q : -1;
        $tel = Customer::phoneDigits($q);
        $rows = Customer::whereNotNull('codcli')
            ->where(fn ($w) => $w->where('search_name', 'like', "%$n%")->orWhere('search', 'like', "%$n%")->orWhere('codcli', $cod)->when($tel, fn ($x) => $x->orWhere(fn ($y) => $y->phoneLike($tel))))
            ->orderByRaw('CASE WHEN codcli = ? THEN 0 ELSE 1 END', [$cod])->orderByRaw('CASE WHEN search_name LIKE ? THEN 0 ELSE 1 END', ["$n%"])->orderBy('search_name')->limit(10)->get();

        return response()->json($rows->map(fn ($c) => ['id' => $c->id, 'cod' => $c->codcli, 'name' => $c->displayName(), 'nif' => (string) $c->nif, 'city' => (string) $c->city, 'tariff' => (int) ($c->tariff ?? 1)])->values());
    }

    public function index(Request $request)
    {
        $q = trim((string) $request->query('q'));
        $query = Customer::query()->withCount(['machines', 'alerts'])->with('machines:id,customer_id,brand,model');
        if ($q !== '') {
            $esc = fn ($t) => str_replace(['%', '_'], ['\%', '\_'], $t);
            $like = '%'.$esc($q).'%';
            $norm = \App\Services\ArticleCategories::normalize($q);
            $terms = \App\Services\ArticleCategories::terms($q);
            $isCode = ctype_digit(ltrim($q, '#'));
            $codeQ = (int) ltrim($q, '#');
            $tel = Customer::phoneDigits($q);
            $query->where(function ($w) use ($like, $terms, $esc, $isCode, $codeQ, $tel) {
                if ($isCode) {
                    $w->orWhere('codcli', $codeQ);
                }
                if ($tel) {
                    $w->orWhere(fn ($t) => $t->phoneLike($tel)); // teléfono, se escriba como se escriba
                }
                // Todas las palabras en los datos del cliente (sin tildes)… (con «o»: si no, anularía la búsqueda por número o teléfono)
                $w->orWhere(function ($all) use ($terms, $esc) {
                    foreach ($terms as $t) {
                        $all->where('search', 'like', '%'.$esc($t).'%');
                    }
                })
                    // …o la frase en las observaciones / en la flota
                    ->orWhere('factusol_notes', 'like', $like)
                    ->orWhereHas('machines', fn ($m) => $m->where('brand', 'like', $like)
                        ->orWhere('model', 'like', $like)->orWhere('serial', 'like', $like)->orWhere('parts', 'like', $like)
                        ->orWhereRaw("(COALESCE(brand,'') || ' ' || model) LIKE ?", [$like]));
            });
            // Relevancia: empieza por lo buscado → lo lleva en el nombre → coincide por otros datos
            if ($isCode) {
                $query->orderByRaw('CASE WHEN codcli = ? THEN 0 ELSE 1 END', [$codeQ]);
            }
            $query->orderByRaw('CASE WHEN search_name LIKE ? THEN 0 WHEN search_name LIKE ? THEN 1 ELSE 2 END', [$esc($norm).'%', '%'.$esc($norm).'%']);
        }
        $customers = $query->orderBy('name')->paginate(30)->withQueryString();

        return view('customers.index', ['customers' => $customers, 'q' => $q, 'total' => Customer::count()]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:190'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:190'],
            'city' => ['nullable', 'string', 'max:120'],
        ]);
        $c = Customer::create($data);
        Activity::log('cliente_creado', $c->name);

        return redirect('/clientes/'.$c->id)->with('ok', 'Cliente creado.');
    }

    public function show(Customer $customer)
    {
        $customer->load(['notes.user', 'machines', 'alerts']);
        $tasks = \App\Models\Task::with(['assignee', 'creator'])->where('customer_id', $customer->id)->pending()->orderByRaw('due_date IS NULL')->orderBy('due_date')->get();
        $doneTasks = \App\Models\Task::with(['assignee'])->where('customer_id', $customer->id)->whereNotNull('done_at')->orderByDesc('done_at')->limit(5)->get();
        $users = \App\Models\User::orderBy('name')->get(['id', 'name']);
        $panelQuotes = \App\Models\Quote::with('machine')->where('customer_id', $customer->id)->orderByDesc('id')->limit(10)->get();
        $repurchase = $customer->codcli ? \App\Http\Controllers\RepurchaseController::compute($customer->codcli)->sortByDesc('late')->values() : collect();

        // Pedidos de la web de este cliente (por email o teléfono). Si la tienda falla, la ficha sigue funcionando.
        $orders = [];
        $ordersError = null;
        $needle = $customer->email ?: $customer->bestPhone();
        if ($needle && WooClient::configured()) {
            try {
                [$orders] = (new WooClient)->get('orders', ['search' => $needle, 'per_page' => 20, 'orderby' => 'date', 'order' => 'desc'], 300);
            } catch (\Throwable $e) {
                $ordersError = $e->getMessage();
            }
        }

        // Piezas y filtros de cada máquina como lista legible; las referencias HIFI enlazan al proveedor.
        $items = [];
        $refs = [];
        foreach ($customer->machines as $m) {
            $items[$m->id] = PartsParser::items($m->parts);
            foreach ($items[$m->id] as $it) {
                if ($it['hifi']) {
                    $refs[] = $it['ref'];
                }
            }
        }
        // En Proveedores las referencias HIFI van con espacio ("SO 115"); aquí se comparan sin espacios.
        $known = collect();
        if ($refs) {
            $refs = array_values(array_unique($refs));
            $known = SupplierReference::where(function ($w) use ($refs) {
                foreach ($refs as $r) {
                    $w->orWhereRaw("REPLACE(UPPER(ref), ' ', '') = ?", [$r]);
                }
            })->get()->keyBy(fn ($r) => str_replace(' ', '', strtoupper($r->ref)));
        }
        $refCount = collect($items)->flatten(1)->where('ref', '!=', '')->count();

        // Ventas en FactuSOL: pedidos pendientes y últimos albaranes (lo servido), con sus líneas.
        $quotes = $customer->codcli ? $customer->docs()->where('type', 'presupuesto')->where('status', 0)->with('lines')->limit(10)->get() : collect();
        $pending = $customer->codcli ? $customer->docs()->where('type', 'pedido')->whereNotIn('status', [2, 4])->with('lines')->limit(10)->get() : collect();
        $portalOrders = $customer->portalOrders()->with('lines', 'machine')->limit(10)->get();
        $receipts = $pending->isNotEmpty() ? \App\Models\OrderLineReceipt::whereIn('doc_id', $pending->pluck('id'))->get()->groupBy('doc_id') : collect();
        $progress = $pending->mapWithKeys(fn ($d) => [$d->id => \App\Services\OrderProgress::of($d, $receipts->get($d->id, collect()))]);
        $albaranes = $customer->codcli ? $customer->docs()->where('type', 'albaran')->with('lines')->limit(5)->get() : collect();
        $yearTotal = $customer->codcli ? (float) $customer->docs()->where('type', 'albaran')->where('year', (int) date('Y'))->sum('base') : 0;
        $prevTotal = $customer->codcli ? (float) $customer->docs()->where('type', 'albaran')->where('year', (int) date('Y') - 1)->sum('base') : 0;
        $albCount = $customer->codcli ? $customer->docs()->where('type', 'albaran')->count() : 0;

        // Ventas por máquina: en la referencia del albarán se apunta la máquina ("D8N", "L150H").
        $sales = [];
        if ($customer->codcli && $customer->machines->isNotEmpty()) {
            $refs = $customer->docs()->where('type', 'albaran')->whereNotNull('ref')->get(['ref', 'base', 'date']);
            foreach ($customer->machines as $m) {
                $model = mb_strtoupper(trim($m->model));
                if (mb_strlen($model) < 3) {
                    continue;
                }
                $hit = $refs->filter(fn ($d) => str_contains(mb_strtoupper($d->ref), $model));
                if ($hit->isNotEmpty()) {
                    $sales[$m->id] = ['n' => $hit->count(), 'total' => (float) $hit->sum('base'), 'last' => optional($hit->max('date'))->format('d/m/Y')];
                }
            }
        }

        return view('customers.show', compact('customer', 'orders', 'ordersError', 'items', 'known', 'refCount', 'pending', 'progress', 'portalOrders', 'albaranes', 'yearTotal', 'prevTotal', 'albCount', 'sales', 'tasks', 'doneTasks', 'users', 'repurchase', 'quotes', 'panelQuotes'));
    }

    public function addAlert(Request $request, Customer $customer)
    {
        $data = $request->validate(['text' => ['required', 'string', 'max:500'], 'kind' => ['required', 'in:pago,descuento,facturacion,aviso']]);
        $customer->alerts()->create($data + ['source' => 'panel', 'user_id' => auth()->id(), 'active' => true]);
        Activity::log('aviso_cliente', (string) $customer->id);

        return back()->with('ok', 'Aviso añadido.');
    }

    public function dismissAlert(Customer $customer, \App\Models\CustomerAlert $alert)
    {
        abort_unless($alert->customer_id === $customer->id, 404);
        $alert->update(['active' => false]);

        return back()->with('ok', 'Aviso quitado.');
    }

    public function addNote(Request $request, Customer $customer)
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);
        CustomerNote::create(['customer_id' => $customer->id, 'user_id' => auth()->id(), 'body' => $data['body']]);
        Activity::log('nota_cliente', (string) $customer->id);

        return back()->with('ok', 'Nota guardada.');
    }

    public function deleteNote(Customer $customer, CustomerNote $note)
    {
        abort_unless($note->customer_id === $customer->id, 404);
        abort_unless(auth()->user()->isAdmin() || $note->user_id === auth()->id(), 403);
        $note->delete();

        return back()->with('ok', 'Nota borrada.');
    }

    /** Móvil, teléfono fijo y correo del cliente: se escriben en su ficha de FactuSOL y en el panel. */
    /** Cambia el nombre fiscal en FactuSOL (y el comercial si era igual) y en sus presupuestos que llevaban el nombre anterior. */
    public function updateName(Request $request, Customer $customer)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);
        $new = mb_substr(mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $data['name']))), 0, 100);
        if (! $customer->codcli) {
            return back()->withErrors(['fs' => 'Este cliente no está en FactuSOL.']);
        }
        $cod = (int) $customer->codcli;
        $year = (int) now('Europe/Madrid')->year;
        $quotes = 0;
        try {
            $api = new \App\Services\FactusolClient;
            $row = $api->table($year, 'F_CLI', 'CODCLI = '.$cod)[0] ?? null;
            if (! $row) {
                throw new \RuntimeException('No encuentro el cliente '.$cod.' en FactuSOL.');
            }
            $old = trim((string) ($row['NOFCLI'] ?? ''));
            if ($old === $new) {
                return back()->with('ok', 'El nombre ya era ese.');
            }
            $upd = ['CODCLI' => $cod, 'NOFCLI' => $new];
            if (array_key_exists('NOCCLI', $row) && (trim((string) $row['NOCCLI']) === '' || trim((string) $row['NOCCLI']) === $old)) {
                $upd['NOCCLI'] = $new;
            }
            $api->update($year, 'F_CLI', $upd);
            // Presupuestos de este cliente que todavía llevan el nombre anterior en la cabecera.
            $oldSql = str_replace("'", "''", $old);
            foreach ($api->query($year, "SELECT TIPPRE, CODPRE FROM F_PRE WHERE CLIPRE = $cod AND CNOPRE = '$oldSql'") as $p) {
                $api->update($year, 'F_PRE', ['TIPPRE' => $p['TIPPRE'], 'CODPRE' => (int) $p['CODPRE'], 'CNOPRE' => $new]);
                \App\Models\FsDoc::where('type', 'presupuesto')->where('year', $year)->where('code', (int) $p['CODPRE'])->update(['customer_name' => $new]);
                $quotes++;
            }
        } catch (\Throwable $e) {
            return back()->withErrors(['fs' => 'FactuSOL no ha aceptado el cambio: '.$e->getMessage()]);
        }
        $customer->update(['name' => $new] + (isset($upd['NOCCLI']) ? ['trade_name' => $new] : []));
        Activity::log('cliente_nombre', $customer->id.': '.$old.' → '.$new);

        return back()->with('ok', 'Nombre cambiado en FactuSOL'.($quotes ? " y en $quotes presupuesto(s)." : '.'));
    }

    /** Pone al cliente en IVA general (sin recargo de equivalencia ni IVA especial) en FactuSOL. */
    public function ivaGeneral(Customer $customer)
    {
        abort_unless(auth()->user()->canSeeSales() && $customer->codcli, 403);
        try {
            $api = new \App\Services\FactusolClient;
            $year = (int) date('Y');
            $api->update($year, 'F_CLI', ['CODCLI' => (int) $customer->codcli, 'REQCLI' => 0, 'IVACLI' => 0]);
            $row = $api->table($year, 'F_CLI', 'CODCLI = '.(int) $customer->codcli)[0] ?? null;
            if (! $row || (int) ($row['REQCLI'] ?? 1) !== 0 || (int) ($row['IVACLI'] ?? 1) !== 0) {
                throw new \RuntimeException('FactuSOL no ha guardado el cambio.');
            }
        } catch (\Throwable $e) {
            return back()->withErrors(['fs' => $e->getMessage()]);
        }
        Activity::log('cliente_iva_general', "cliente {$customer->codcli}");

        return back()->with('ok', "Cliente {$customer->codcli}: IVA general en FactuSOL.");
    }

    public function updateContact(Request $request, Customer $customer)
    {
        $data = $request->validate(['mobile' => ['nullable', 'string', 'max:30'], 'phone' => ['nullable', 'string', 'max:30'], 'email' => ['nullable', 'email', 'max:100']]);
        $mobile = trim((string) ($data['mobile'] ?? ''));
        $phone = trim((string) ($data['phone'] ?? '')) ?: $mobile;
        $email = trim((string) ($data['email'] ?? ''));
        if (! $customer->codcli) {
            return back()->withErrors(['fs' => 'Este cliente no está en FactuSOL.']);
        }
        try {
            $api = new \App\Services\FactusolClient;
            $year = (int) now('Europe/Madrid')->year;
            $row = $api->table($year, 'F_CLI', 'CODCLI = '.(int) $customer->codcli)[0] ?? null;
            if (! $row) {
                throw new \RuntimeException('No encuentro el cliente '.$customer->codcli.' en FactuSOL.');
            }
            $upd = ['CODCLI' => (int) $customer->codcli, 'TELCLI' => $phone, 'EMACLI' => $email];
            if (array_key_exists('MOVCLI', $row)) {
                $upd['MOVCLI'] = $mobile;
            }
            $api->update($year, 'F_CLI', $upd);
        } catch (\Throwable $e) {
            return back()->withErrors(['fs' => 'FactuSOL no ha aceptado el cambio: '.$e->getMessage()]);
        }
        $customer->update(['mobile' => $mobile ?: null, 'phone' => $phone ?: null, 'email' => $email ?: null]);
        Activity::log('cliente_contacto', (string) $customer->id);

        return back()->with('ok', 'Teléfono y correo guardados en FactuSOL.');
    }

    public function addMachine(Request $request, Customer $customer)
    {
        $data = $request->validate([
            'type' => ['nullable', 'string', 'max:60'],
            'brand' => ['nullable', 'string', 'max:80'],
            'model' => ['required', 'string', 'max:120'],
            'year' => ['nullable', 'integer', 'min:1950', 'max:2100'],
            'serial' => ['nullable', 'string', 'max:80'],
            'parts' => ['nullable', 'string', 'max:4000'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $machine = $customer->machines()->create($data);
        Activity::log('maquina_alta', (string) $customer->id);
        $fs = self::fleetToFactusol($customer, $machine);

        return back()->with('ok', 'Máquina añadida a la flota'.($fs === true ? ' y a las observaciones de FactuSOL.' : '.'.($fs ? ' FactuSOL: '.$fs : '')));
    }

    /** Botón de la máquina: apuntarla en las observaciones del cliente en FactuSOL. */
    public function machineToFactusol(Customer $customer, Machine $machine)
    {
        abort_unless($machine->customer_id === $customer->id, 404);
        $fs = self::fleetToFactusol($customer, $machine);

        return $fs === true ? back()->with('ok', 'Máquina apuntada en las observaciones de FactuSOL.')
            : ($fs === null ? back()->with('ok', 'Ya estaba en las observaciones de FactuSOL.') : back()->withErrors(['fs' => 'FactuSOL: '.$fs]));
    }

    /**
     * Añade la máquina a las observaciones (OBSCLI) del cliente en FactuSOL con el formato de siempre
     * («MARCA MODELO - Nº SERIE año AAAA»), salvo que su nº de serie ya esté apuntado.
     *
     * @return true|null|string true = apuntada, null = ya estaba, string = error
     */
    public static function fleetToFactusol(Customer $customer, Machine $machine): bool|string|null
    {
        if (! $customer->codcli) {
            return 'el cliente no está en FactuSOL';
        }
        $line = trim(mb_strtoupper(trim(($machine->brand ?? '').' '.$machine->model)).($machine->serial ? ' - '.mb_strtoupper($machine->serial) : '').($machine->year ? ' año '.$machine->year : ''));
        try {
            $api = new \App\Services\FactusolClient;
            $year = (int) now('Europe/Madrid')->year;
            $row = $api->table($year, 'F_CLI', 'CODCLI = '.(int) $customer->codcli)[0] ?? null;
            if (! $row) {
                return 'no encuentro el cliente '.$customer->codcli;
            }
            $obs = rtrim((string) ($row['OBSCLI'] ?? ''));
            $norm = fn ($x) => preg_replace('/[^A-Z0-9]/', '', mb_strtoupper((string) $x));
            if (($machine->serial && str_contains($norm($obs), $norm($machine->serial))) || str_contains($norm($obs), $norm($line))) {
                return null;
            }
            $new = ($obs !== '' ? $obs."\r\n" : '').$line;
            $api->update($year, 'F_CLI', ['CODCLI' => (int) $customer->codcli, 'OBSCLI' => $new]);
            $chk = $api->table($year, 'F_CLI', 'CODCLI = '.(int) $customer->codcli)[0] ?? null;
            if (! $chk || ! str_contains((string) ($chk['OBSCLI'] ?? ''), $line)) {
                return 'no se ha guardado (puede que el campo esté lleno)';
            }
            $customer->update(['factusol_notes' => collect([(string) $chk['OBSCLI'], (string) ($chk['MEMCLI'] ?? '')])->map(fn ($x) => trim($x))->filter()->unique()->implode("\n\n")]);
            Activity::log('maquina_factusol', $customer->id.': '.$line);

            return true;
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
    }

    public function ignoreProposal(Request $request, Customer $customer)
    {
        $data = $request->validate(['key' => ['required', 'string', 'max:120']]);
        \App\Services\FleetProposals::ignore($customer, $data['key']);

        return back()->with('ok', 'Propuesta descartada.');
    }

    public function updateMachine(Request $request, Customer $customer, Machine $machine)
    {
        abort_unless($machine->customer_id === $customer->id, 404);
        $data = $request->validate([
            'type' => ['nullable', 'string', 'max:60'], 'brand' => ['nullable', 'string', 'max:80'], 'model' => ['required', 'string', 'max:120'],
            'year' => ['nullable', 'integer', 'min:1950', 'max:2100'], 'serial' => ['nullable', 'string', 'max:80'],
            'tons' => ['nullable', 'numeric', 'min:0', 'max:999'],
            'parts' => ['nullable', 'string', 'max:4000'], 'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $data['tons'] = $request->filled('tons') ? (float) str_replace(',', '.', (string) $request->input('tons')) : null;
        $machine->update($data + ['review' => false]);
        Activity::log('maquina_editada', (string) $machine->id);

        return back()->with('ok', 'Máquina actualizada.');
    }

    /** Botón "Actualizar desde FactuSOL" en la ficha: relee el cliente y rehace su flota/avisos. */
    public function refreshFleet(Customer $customer)
    {
        abort_unless($customer->codcli, 404);
        try {
            (new \App\Services\FactusolSync)->syncOne((int) $customer->codcli);
            $st = \App\Services\FleetImporter::reimport($customer->fresh());
        } catch (\Throwable $e) {
            return back()->with('error', 'No se ha podido actualizar desde FactuSOL: '.$e->getMessage());
        }

        return back()->with('ok', "Flota actualizada desde FactuSOL: {$st['new']} nuevas, {$st['updated']} actualizadas, {$st['removed']} quitadas.");
    }

    public function confirmMachine(Customer $customer, Machine $machine)
    {
        abort_unless($machine->customer_id === $customer->id, 404);
        $machine->update(['review' => false]);

        return back()->with('ok', 'Máquina confirmada.');
    }

    public function deleteMachine(Customer $customer, Machine $machine)
    {
        abort_unless($machine->customer_id === $customer->id, 404);
        $machine->delete();
        Activity::log('maquina_baja', (string) $customer->id);

        return back()->with('ok', 'Máquina quitada.');
    }

    /** Solo se pueden borrar clientes creados en el panel; los de FactuSOL los gestiona FactuSOL. */
    public function destroy(Customer $customer)
    {
        abort_if($customer->codcli !== null, 403, 'Los clientes de FactuSOL no se borran desde el panel.');
        abort_if((int) \App\Models\Setting::get('nocli_customer_id') === (int) $customer->id, 403, 'Esta ficha agrupa los presupuestos sin cliente y no se puede borrar.');
        Activity::log('cliente_borrado', $customer->name);
        $customer->delete();

        return redirect('/clientes')->with('ok', 'Cliente borrado.');
    }

    /** Alta de un cliente nuevo en FactuSOL desde el panel (todo en mayúsculas salvo el correo; tarifa 1 por defecto). */
    public function createForm()
    {
        abort_unless(auth()->user()->canSeeSales(), 403);

        return view('customers.create');
    }

    public function create(Request $request)
    {
        abort_unless(auth()->user()->canSeeSales(), 403);
        $d = $request->validate([
            'name' => ['required', 'string', 'max:100'], 'nif' => ['nullable', 'string', 'max:20'], 'address' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:60'], 'postcode' => ['nullable', 'string', 'max:10'], 'province' => ['nullable', 'string', 'max:60'],
            'phone' => ['nullable', 'string', 'max:30'], 'email' => ['nullable', 'email', 'max:100'], 'tariff' => ['nullable', 'integer', 'min:1', 'max:6'],
        ]);
        foreach (['nif', 'address', 'city', 'postcode', 'province', 'phone', 'email'] as $k) {
            $d[$k] = (string) ($d[$k] ?? '');
        }
        try {
            $r = (new \App\Services\CustomerCreator)->create($d);
        } catch (\Throwable $e) {
            return back()->withInput()->withErrors(['fs' => $e->getMessage()]);
        }
        $c = Customer::where('codcli', $r['code'])->first();

        return redirect($c ? '/clientes/'.$c->id : '/clientes')->with('ok', "Cliente {$r['code']} ({$r['name']}) creado en FactuSOL.");
    }

    /** Lee los datos de un cliente de un texto pegado (WhatsApp, correo) para rellenar el formulario de alta. */
    public function parseText(Request $request)
    {
        abort_unless(auth()->user()->canSeeSales(), 403);
        $d = $request->validate(['texto' => ['required', 'string', 'max:4000']]);
        try {
            return response()->json(['ok' => true, 'data' => \App\Services\AiDocReader::customerFromText($d['texto'])]);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }
}
