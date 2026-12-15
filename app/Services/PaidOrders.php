<?php

namespace App\Services;

use App\Http\Controllers\OrdersController;
use App\Http\Controllers\QuotesController;
use App\Models\Quote;
use App\Models\QuoteLine;
use App\Models\Setting;
use App\Models\Task;
use Illuminate\Support\Facades\DB;

/**
 * Lo cobrado por la web pasa solo a FactuSOL como pedido de cliente:
 *  A) presupuestos del panel pagados con su enlace de pago, y
 *  B) pedidos normales de la tienda ya pagados (estado «Procesando»).
 * Lo llama la sincronización automática. Cada caso se intenta una sola vez; si algo impide crear el pedido
 * (cliente que no está en FactuSOL, línea sin referencia…) se deja un aviso en Tareas y no se inventa nada.
 */
class PaidOrders
{
    public function run(): array
    {
        if (! WooClient::configured()) {
            return [];
        }
        $log = [];
        foreach ([fn () => $this->quotes(), fn () => $this->webOrders(), fn () => $this->orphanLinks(), fn () => $this->markPaidAlbaranes()] as $step) {
            try {
                $log = array_merge($log, $step());
            } catch (\Throwable $e) {
                $log[] = 'cobros web ERROR '.mb_substr($e->getMessage(), 0, 120);
            }
        }

        return $log;
    }

    /**
     * D) Albaranes de pedidos ya cobrados (pagados en la web, o con la línea «COBRADO …» puesta a mano):
     * se marcan como cobrados en FactuSOL (COBALB = 1), igual que se hace a mano. Solo albaranes sin facturar.
     */
    public function markPaidAlbaranes(?int $year = null): array
    {
        $year = $year ?: (int) date('Y');
        $api = new FactusolClient;
        $paid = collect($api->query($year, "SELECT DISTINCT CODLPC FROM F_LPC WHERE TIPLPC = '1' AND DESLPC LIKE 'COBRADO%'"))
            ->pluck('CODLPC')->map(fn ($c) => (int) $c)->filter()->values();
        if ($paid->isEmpty()) {
            return [];
        }
        $log = [];
        foreach ($paid->chunk(150) as $chunk) {
            $in = $chunk->map(fn ($c) => "'1-".str_pad((string) $c, 6, '0', STR_PAD_LEFT)."'")->join(',');
            $albs = $api->query($year, "SELECT CODALB, PEDALB FROM F_ALB WHERE TIPALB = '1' AND ESTALB = 0 AND COBALB = 0 AND PEDALB IN ($in)");
            foreach ($albs as $a) {
                $alb = (int) $a['CODALB'];
                $api->update($year, 'F_ALB', ['TIPALB' => 1, 'CODALB' => $alb, 'COBALB' => 1]);
                $now = (int) ($api->table($year, 'F_ALB', "TIPALB = 1 AND CODALB = $alb")[0]['COBALB'] ?? 0);
                if ($now !== 1) {
                    $log[] = "albarán $alb (pedido {$a['PEDALB']} cobrado) NO se ha podido marcar como cobrado";

                    continue;
                }
                \App\Models\FsDoc::where('type', 'albaran')->where('year', $year)->where('code', $alb)->update(['paid' => 1]);
                Activity::log('albaran_cobro', "$year/$alb cobrado 0 → 1 (pedido {$a['PEDALB']} ya cobrado)", null);
                $log[] = "albarán $alb marcado como cobrado (pedido {$a['PEDALB']})";
            }
        }

        return $log;
    }

    private static function task(?int $customerId, string $title, string $notes): void
    {
        Task::create(['customer_id' => $customerId, 'title' => mb_substr($title, 0, 300), 'notes' => $notes, 'due_date' => now('Europe/Madrid')->toDateString()]);
    }

    /**
     * Las dos líneas de texto que se ponen a mano en los pedidos cobrados: dirección de envío con teléfono
     * y «COBRADO dd-mm-aa». La dirección sale del pedido web (envío o facturación); si no, de la ficha del cliente.
     */
    public static function notes(array $o, ?\App\Models\Customer $c): array
    {
        $s = array_filter((array) ($o['shipping'] ?? []));
        $b = (array) ($o['billing'] ?? []);
        $a = ! empty($s['address_1']) ? $s : $b;
        $street = trim(trim((string) ($a['address_1'] ?? '')).' '.trim((string) ($a['address_2'] ?? '')));
        $cp = trim((string) ($a['postcode'] ?? ''));
        $city = trim((string) ($a['city'] ?? ''));
        $prov = trim((string) ($a['state'] ?? ''));
        if (preg_match('/^[A-Z]{1,2}$/', $prov)) {
            $prov = \App\Support\EsProvinces::name($prov) ?? $prov;
        }
        if ($street === '' && $c) {
            [$street, $cp, $city, $prov] = [(string) $c->address, (string) $c->postcode, (string) $c->city, (string) $c->province];
        }
        $tel = preg_replace('/\D+/', '', (string) (($s['phone'] ?? '') ?: ($b['phone'] ?? '') ?: ($c?->mobile ?: $c?->phone)));
        $tel = preg_replace('/^(?:0034|34)(?=\d{9}$)/', '', $tel);
        $telF = strlen($tel) === 9 ? substr($tel, 0, 3).' '.substr($tel, 3, 3).' '.substr($tel, 6) : $tel;
        $lines = [];
        $addr = implode("\r\n", array_filter([
            trim($street),
            trim($cp.' '.$city.($prov !== '' && mb_strtolower($prov) !== mb_strtolower($city) ? ' ('.$prov.')' : '')),
            $telF !== '' ? 'Tel.: '.$telF : '',
        ]));
        if ($addr !== '') {
            $lines[] = $addr;
        }
        $paid = (string) (($o['date_paid'] ?? '') ?: '');
        // date_paid de WooCommerce ya va en hora de la tienda (Madrid)
        $lines[] = 'COBRADO '.(preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $paid, $m) ? $m[3].'-'.$m[2].'-'.substr($m[1], 2) : now('Europe/Madrid')->format('d-m-y'));

        return $lines;
    }

    /** A) Presupuestos con enlace de pago: al cobrarse, pedido en FactuSOL. */
    private function quotes(): array
    {
        $log = [];
        // Los más recientes primero y sin quedarse cortos: con más de 25 enlaces sin pagar, los nuevos no se miraban nunca.
        $pend = Quote::whereNotNull('pay_order_id')->whereNull('pay_note')->where('updated_at', '>=', now()->subDays(90))
            ->orderByDesc('updated_at')->limit(150)->get();
        foreach ($pend as $q) {
            (new PayLink)->refresh($q);
            if (! PayLink::isPaid($q)) {
                continue;
            }
            $q->load('customer');
            if ($q->fs_order_code) {
                $q->update(['pay_note' => 'ya era el pedido '.$q->fs_order_code]);

                continue;
            }
            // ¿Alguien ya hizo el pedido a mano en FactuSOL (mismo cliente y mismo importe, estos días)? Entonces no se duplica.
            $codcli = (int) ($q->customer->codcli ?? 0);
            $dup = $codcli ? \App\Models\FsDoc::where('type', 'pedido')->where('codcli', $codcli)
                ->where('date', '>=', now('Europe/Madrid')->subDays(5)->toDateString())->get()
                ->first(fn ($d) => abs((float) $d->total - (float) $q->total) < 0.02) : null;
            if ($dup) {
                $q->update(['pay_note' => 'ya estaba el pedido '.$dup->code.' (hecho a mano)']);
                self::task($q->customer_id, 'Cobrado en la web: presupuesto '.$q->number.' (pedido '.$dup->code.' ya hecho a mano)', 'El cliente ha pagado '.eur($q->total).' (pedido web nº '.$q->pay_order_id.'). No se ha creado otro pedido en FactuSOL porque ya existe el pedido '.$dup->code.' del mismo cliente y por el mismo importe. Márcalo como cobrado.');
                $log[] = "presupuesto {$q->number} cobrado: ya existía el pedido {$dup->code}";

                continue;
            }
            try {
                QuoteSync::flush($q);
                try {
                    [$wo] = (new WooClient)->get('orders/'.$q->pay_order_id, [], 60);
                } catch (\Throwable $e) {
                    $wo = []; // sin el pedido web, la dirección sale de la ficha del cliente
                }
                $wo = is_array($wo) ? $wo : [];
                // Presupuesto a un teléfono o nombre suelto: con los datos de facturación del pago se da de alta el cliente
                if ((int) $q->customer_id === Quote::noClientId()) {
                    $this->giveCustomer($q, $wo);
                    $q->refresh()->load('customer');
                }
                $r = (new OrderExporter)->export($q, self::notes($wo, $q->customer));
                $q->update(['pay_note' => 'pedido '.$r['code']]);
                self::task($q->customer_id, 'Cobrado en la web: presupuesto '.$q->number.' → pedido '.$r['code'].' en FactuSOL', 'El cliente ha pagado con tarjeta '.eur($q->total).' (pedido web nº '.$q->pay_order_id.'). El pedido se ha creado solo en FactuSOL.');
                $log[] = "presupuesto {$q->number} cobrado → pedido {$r['code']}";
            } catch (\Throwable $e) {
                $msg = mb_substr($e->getMessage(), 0, 250);
                $q->update(['pay_note' => 'error: '.$msg]);
                self::task($q->customer_id, 'Cobrado en la web: presupuesto '.$q->number.' (falta pasarlo a pedido)', 'El cliente ha pagado con tarjeta '.eur($q->total).' (pedido web nº '.$q->pay_order_id.'), pero no se ha podido crear el pedido en FactuSOL: '.$msg."\n→ Abre el presupuesto y pulsa «Pasar a pedido en FactuSOL».");
                $log[] = "presupuesto {$q->number} cobrado, pedido NO creado";
            }
        }

        return $log;
    }

    /**
     * Presupuesto sin ficha ya cobrado: busca al cliente por NIF o correo y, si no está, lo da de alta en FactuSOL
     * con los datos de facturación que rellenó al pagar. Después pone el presupuesto a su nombre (también en FactuSOL).
     */
    private function giveCustomer(Quote $q, array $wo): void
    {
        $b = (array) ($wo['billing'] ?? []);
        $meta = collect($wo['meta_data'] ?? []);
        $val = fn (string $key) => (string) ($meta->first(fn ($m) => ($m['key'] ?? '') === $key)['value'] ?? '');
        $nif = $val('_billing_nif') ?: (string) ($meta->first(fn ($m) => preg_match('/nif|cif|dni|vat/i', (string) ($m['key'] ?? '')))['value'] ?? '');
        $customer = $wo ? OrdersController::findCustomer($wo, $nif !== '' ? $nif : null) : null;
        if (! $customer) {
            $name = trim((string) ($b['company'] ?? '')) ?: trim(($b['first_name'] ?? '').' '.($b['last_name'] ?? ''));
            if (! preg_match('/\p{L}{2,}/u', $name)) {
                throw new \RuntimeException('el presupuesto no tiene ficha de cliente y al pagar no se ha indicado el nombre (NIF '.($nif ?: 'sin indicar').', '.($b['email'] ?? '').'). Crea el cliente en FactuSOL, pon el presupuesto a su nombre y pásalo a pedido.');
            }
            $prov = $val('_billing_state_txt') ?: (string) ($b['state'] ?? '');
            if (preg_match('/^[A-Z]{1,2}$/', $prov)) {
                $prov = \App\Support\EsProvinces::name($prov) ?? $prov;
            }
            $r = (new CustomerCreator)->create([
                'name' => $name, 'nif' => $nif, 'address' => trim(($b['address_1'] ?? '').' '.($b['address_2'] ?? '')),
                'city' => (string) ($b['city'] ?? ''), 'postcode' => (string) ($b['postcode'] ?? ''), 'province' => $prov,
                'phone' => (string) ($b['phone'] ?? ''), 'email' => (string) ($b['email'] ?? ''),
            ]);
            $customer = \App\Models\Customer::where('codcli', $r['code'])->first();
            if (! $customer) {
                throw new \RuntimeException('cliente '.$r['code'].' creado en FactuSOL, pero aún no está en el panel. Sincroniza y pasa el presupuesto a pedido.');
            }
        }
        if ($q->fs_code && ! $q->isDraftDoc()) {
            (new QuoteExporter)->setCustomer($q, $customer);
        }
        $old = (string) $q->customer_name;
        $q->update(['customer_id' => $customer->id, 'customer_name' => null]);
        Activity::log('presupuesto_cambio_cliente', $q->number.': '.$old.' → '.$customer->displayName().' (al cobrarse en la web)');
    }

    /**
     * C) Enlaces de pago huérfanos: pedidos «pendiente de pago» que creó el panel para un presupuesto que ya no los usa
     * (presupuesto borrado o enlace rehecho). Se borran de la tienda para que no se puedan pagar ni confundan en la lista.
     */
    private function orphanLinks(): array
    {
        // Los enlaces de pago se guardan en la tienda con el estado propio «enlace-pago» (no salen en la lista de pedidos);
        // los antiguos pueden seguir en «pendiente».
        [$orders] = (new WooClient)->get('orders', ['status' => 'pending,enlace-pago', 'per_page' => 50, 'orderby' => 'date', 'order' => 'desc'], 120);
        $log = [];
        foreach ($orders as $o) {
            $id = (int) ($o['id'] ?? 0);
            $presu = collect($o['meta_data'] ?? [])->firstWhere('key', '_parsur_presupuesto')['value'] ?? null;
            if (! $id || ! $presu || ($o['created_via'] ?? '') !== 'rest-api') {
                continue;
            }
            if (strtotime((string) ($o['date_created_gmt'] ?? 'now').'Z') > time() - 3600) {
                continue; // recién creado: se deja en paz
            }
            if (Quote::where('pay_order_id', $id)->exists()) {
                continue;
            }
            (new WooClient)->send('DELETE', 'orders/'.$id, ['force' => true], [404, 410]);
            $log[] = "enlace de pago huérfano borrado: pedido web $id ($presu)";
        }

        return $log;
    }

    /** B) Pedidos de la tienda ya pagados: pedido en FactuSOL si el cliente y las referencias existen. */
    /**
     * Alta en FactuSOL del cliente de un pedido web pagado que no estaba (ni por NIF ni por correo).
     * Devuelve [Customer, código FactuSOL]. Si el NIF ya existe en FactuSOL, usa ese cliente.
     */
    private static function createWebCustomer(array $o, string $nif): array
    {
        $b = (array) ($o['billing'] ?? []);
        $s = array_filter((array) ($o['shipping'] ?? []));
        $name = trim((string) ($b['company'] ?? '')) ?: trim(trim((string) ($b['first_name'] ?? '')).' '.trim((string) ($b['last_name'] ?? '')));
        if ($name === '') {
            throw new \RuntimeException('el pedido no trae nombre');
        }
        $a = ! empty($b['address_1']) ? $b : $s;
        $prov = trim((string) ($a['state'] ?? ''));
        if (preg_match('/^[A-Z]{1,2}$/', $prov)) {
            $prov = \App\Support\EsProvinces::name($prov) ?? $prov;
        }
        $tel = preg_replace('/\D+/', '', (string) (($b['phone'] ?? '') ?: ($s['phone'] ?? '')));
        $tel = preg_replace('/^(?:0034|34)(?=\d{9}$)/', '', $tel);
        $data = [
            'name' => $name, 'nif' => $nif,
            'address' => trim(trim((string) ($a['address_1'] ?? '')).' '.trim((string) ($a['address_2'] ?? ''))),
            'city' => (string) ($a['city'] ?? ''), 'postcode' => (string) ($a['postcode'] ?? ''), 'province' => $prov,
            'phone' => $tel, 'email' => mb_strtolower(trim((string) ($b['email'] ?? ''))),
        ];
        try {
            $code = (int) (new CustomerCreator)->create($data)['code'];
        } catch (\RuntimeException $e) {
            if (preg_match('/Ya existe en FactuSOL: cliente (\d+)/', $e->getMessage(), $m)) {
                (new FactusolSync)->syncOne((int) $m[1]);
                $c = \App\Models\Customer::where('codcli', (int) $m[1])->first();
                if ($c) {
                    return [$c, null];
                }
            }
            throw $e;
        }
        $c = \App\Models\Customer::where('codcli', $code)->first();
        if (! $c) {
            throw new \RuntimeException("cliente $code creado en FactuSOL pero no aparece en el panel");
        }

        return [$c, $code];
    }

    private function webOrders(): array
    {
        $from = Setting::get('web_auto_from');
        if (! $from) {
            Setting::put('web_auto_from', now()->utc()->format('Y-m-d\TH:i:s')); // solo lo que se cobre a partir de ahora

            return [];
        }
        [$orders] = (new WooClient)->get('orders', ['status' => 'processing', 'after' => $from, 'per_page' => 20, 'orderby' => 'date', 'order' => 'asc', 'dates_are_gmt' => true], 120);
        $log = [];
        foreach ($orders as $o) {
            $id = (int) ($o['id'] ?? 0);
            if (! $id || DB::table('web_order_imports')->where('order_id', $id)->exists()) {
                continue;
            }
            $num = (string) ($o['number'] ?? $id);
            $mark = function (string $result, string $note) use ($id, $num) {
                DB::table('web_order_imports')->insert(['order_id' => $id, 'number' => $num, 'result' => $result, 'note' => mb_substr($note, 0, 300), 'created_at' => now(), 'updated_at' => now()]);
            };
            $meta = collect($o['meta_data'] ?? []);
            if ($meta->contains(fn ($m) => ($m['key'] ?? '') === '_parsur_presupuesto')) {
                $mark('omitido', 'es el cobro de un presupuesto del panel');

                continue;
            }
            if (Quote::where('ref', 'WEB '.$num)->exists()) {
                $mark('omitido', 'ya se había pasado a mano');

                continue;
            }
            $who = trim(($o['billing']['company'] ?? '') ?: trim(($o['billing']['first_name'] ?? '').' '.($o['billing']['last_name'] ?? '')));
            $total = eur((float) ($o['total'] ?? 0));
            $nif = $meta->first(fn ($m) => preg_match('/nif|cif|dni|vat/i', (string) ($m['key'] ?? '')))['value'] ?? null;
            $customer = OrdersController::findCustomer($o, is_string($nif) ? $nif : null);
            $newCustomer = null;
            if (! $customer) {
                // No está en FactuSOL: se da de alta con los datos del pedido web (en mayúsculas, salvo el correo).
                try {
                    [$customer, $newCustomer] = self::createWebCustomer($o, is_string($nif) ? $nif : '');
                } catch (\Throwable $e) {
                    $customer = null;
                    $log[] = "pedido web $num: no se pudo crear el cliente (".mb_substr($e->getMessage(), 0, 80).')';
                }
            }
            if (! $customer) {
                $mark('sin_cliente', $who);
                self::task(null, 'Pedido web '.$num.' pagado ('.$who.', '.$total.'): falta el cliente en FactuSOL', "El cliente no está en FactuSOL (no coincide ni el NIF ni el correo).\n→ Ve a Pedidos web, abre el ".$num.', pulsa «Crear cliente en FactuSOL» y después «＋ Pedido con estas líneas».');
                $log[] = "pedido web $num: sin cliente en FactuSOL";

                continue;
            }
            $quote = Quote::create([
                'number' => Quote::nextNumber('pedido'), 'customer_id' => $customer->id, 'kind' => 'pedido', 'ref' => 'WEB '.$num,
                'date' => now('Europe/Madrid')->toDateString(), 'status' => 'borrador', 'iva_pct' => 21,
            ]);
            $pos = 0;
            $noRef = 0;
            foreach ($o['line_items'] ?? [] as $li) {
                $sku = trim((string) ($li['sku'] ?? ''));
                $a = $sku !== '' ? QuotesController::findArticle($sku) : null;
                $qty = (float) ($li['quantity'] ?? 1);
                $price = $qty > 0 ? round((float) ($li['total'] ?? 0) / $qty, 4) : (float) ($li['price'] ?? 0);
                if (! $a) {
                    $noRef++;
                }
                QuoteLine::create(['quote_id' => $quote->id, 'pos' => ++$pos, 'art' => $a?->codart ?? ($sku ?: null), 'description' => mb_substr($a?->description ?? (string) ($li['name'] ?? ''), 0, 255), 'qty' => $qty, 'price' => $price, 'discount' => 0, 'total' => round($qty * $price, 2)]);
                // Lubricantes: detrás va la tasa SIGAUS con la misma cantidad, como en FactuSOL (en la web se cobra como cargo aparte)
                $sig = Sigaus::fee($a);
                if ($sig !== null) {
                    QuoteLine::create(['quote_id' => $quote->id, 'pos' => ++$pos, 'art' => Sigaus::ART, 'description' => 'Tasa Sigaus', 'qty' => $qty, 'price' => $sig, 'discount' => 0, 'total' => round($qty * $sig, 2)]);
                }
            }
            // Cobros de presupuestos hechos en la web (P-AAAA-NNNN): las piezas vienen como «cuotas» sin referencia.
            foreach ($o['fee_lines'] ?? [] as $fl) {
                $amt = round((float) ($fl['total'] ?? 0), 4);
                $fname = trim((string) ($fl['name'] ?? ''));
                if ($fname === '' || preg_match('/sigaus/i', $fname)) {
                    continue;
                }
                $noRef++;
                QuoteLine::create(['quote_id' => $quote->id, 'pos' => ++$pos, 'art' => null, 'description' => mb_substr(mb_strtoupper($fname), 0, 255), 'qty' => 1, 'price' => $amt, 'discount' => 0, 'total' => $amt]);
            }
            $ship = (float) ($o['shipping_total'] ?? 0);
            if ($ship > 0) {
                $p = QuotesController::findArticle('PORTE');
                QuoteLine::create(['quote_id' => $quote->id, 'pos' => ++$pos, 'art' => $p?->codart, 'description' => $p?->description ?? 'Portes', 'qty' => 1, 'price' => $ship, 'discount' => 0, 'total' => $ship]);
            }
            $quote->load('lines');
            $quote->recalc();
            $link = '→ Está preparado en el panel como '.$quote->number.': revísalo y pulsa «Crear pedido en FactuSOL».';
            if ($pos === 0 || $noRef > 0) {
                $mark('revisar', $quote->number.': '.$noRef.' línea(s) sin referencia');
                self::task($customer->id, 'Pedido web '.$num.' pagado ('.$total.'): revisar antes de pasarlo a FactuSOL', $noRef.' línea(s) no tienen referencia de FactuSOL, así que no se ha creado el pedido solo.'."\n".$link);
                $log[] = "pedido web $num: preparado, falta revisar";

                continue;
            }
            try {
                $r = (new OrderExporter)->export($quote, self::notes($o, $customer));
                $quote->lines()->delete();
                $quote->delete();
                $mark('ok', 'pedido '.$r['code']);
                self::task($customer->id, 'Pedido web '.$num.' pagado → pedido '.$r['code'].' en FactuSOL', 'Cobrado por la web: '.$total.' ('.$who.'). El pedido se ha creado solo en FactuSOL con '.$r['lines'].' líneas.'
                    .($newCustomer ? ' El cliente no estaba en FactuSOL: se ha dado de alta como cliente '.$newCustomer.' con los datos del pedido web (revísalo).' : '').' Prepáralo y envíalo.');
                $log[] = "pedido web $num → pedido {$r['code']}".($newCustomer ? " (cliente nuevo $newCustomer)" : '');
            } catch (\Throwable $e) {
                $msg = mb_substr($e->getMessage(), 0, 220);
                $mark('error', $quote->number.': '.$msg);
                self::task($customer->id, 'Pedido web '.$num.' pagado ('.$total.'): no se pudo crear en FactuSOL', 'FactuSOL no ha aceptado el pedido: '.$msg."\n".$link);
                $log[] = "pedido web $num: error al crear el pedido";
            }
        }

        return $log;
    }
}
