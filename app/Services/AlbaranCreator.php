<?php

namespace App\Services;

use App\Models\FsDoc;
use App\Models\FsDocLine;
use App\Models\OrderLineReceipt;
use App\Models\PanelAlbaran;
use RuntimeException;

/**
 * Crea en FactuSOL un albarán de cliente con lo que ha llegado de un pedido (aunque sea parcial):
 * inserta F_ALB + F_LAL (enlazado al pedido), descuenta lo servido en F_LPC.PENLPC y actualiza el estado del pedido.
 * La cabecera parte del último albarán real como plantilla; cliente, condiciones e importes salen del pedido.
 */
class AlbaranCreator
{
    private const HDR_COPY = ['CLI', 'CNO', 'CDO', 'CPO', 'CCP', 'CPR', 'CNI', 'TEL', 'CEM', 'AGE', 'TIV', 'REQ', 'ALM', 'FOP',
        'PIVA1', 'PIVA2', 'PIVA3', 'PREC1', 'PREC2', 'PREC3', 'TIVA1', 'TIVA2', 'TIVA3', 'PRO'];

    private function f(array $row, string $k)
    {
        return $row[$k] ?? null;
    }

    public function create(FsDoc $doc): array
    {
        // Aunque el navegador corte la conexión (doble clic, recarga), el alta termina entera: nunca a medias.
        ignore_user_abort(true);
        @set_time_limit(240);
        $year = (int) $doc->year;
        $code = (int) $doc->code;
        // Un solo alta a la vez por pedido: un segundo clic mientras el primero sigue en marcha no crea otro albarán.
        $busy = \Illuminate\Support\Facades\Cache::lock("alb-pedido:$year:$code", 300);
        if (! $busy->get()) {
            throw new RuntimeException("Este pedido ya se está pasando a albarán. Espera unos segundos y recarga la página.");
        }
        try {
            return $this->createLocked($doc, $year, $code);
        } finally {
            try {
                $busy->release();
            } catch (\Throwable $e) {
            }
        }
    }

    private function createLocked(FsDoc $doc, int $year, int $code): array
    {
        $fsLock = FsLock::hold('F_ALB', 60);
        $api = new FactusolClient;

        $ph = $api->table($year, 'F_PCL', "CODPCL = $code")[0] ?? null;
        $pl = $api->table($year, 'F_LPC', "CODLPC = $code");
        if (! $ph || ! $pl) {
            throw new RuntimeException("No se ha podido leer el pedido $code de FactuSOL.");
        }
        if ((int) $ph['ESTPCL'] === 4) {
            throw new RuntimeException('El pedido está anulado.');
        }
        foreach (['PDTO', 'PPPA', 'PPOR', 'PFIN', 'IDTO', 'IPPA', 'IPOR', 'IFIN'] as $p) {
            foreach ([1, 2, 3, 4] as $n) {
                if (abs((float) ($ph["$p{$n}PCL"] ?? 0)) > 0.0001) {
                    throw new RuntimeException('El pedido lleva descuentos o recargos globales; haz este albarán en FactuSOL para no descuadrar importes.');
                }
            }
        }

        // Si en FactuSOL ya no queda nada pendiente, el pedido está servido aunque su estado diga otra cosa: se corrige.
        $pendAll = array_sum(array_map(fn ($l) => max(0.0, (float) $l['PENLPC']), $pl));
        if ($pendAll < 0.0001) {
            if ((int) $ph['ESTPCL'] !== 2) {
                $api->update($year, 'F_PCL', ['TIPPCL' => (string) $ph['TIPPCL'], 'CODPCL' => $code, 'ESTPCL' => 2]);
                $doc->update(['status' => 2]);
            }
            throw new RuntimeException('Este pedido ya está todo servido en FactuSOL; no se crea otro albarán.');
        }

        // Albarán de este pedido que se quedó a medias en un intento anterior (cabecera sin líneas y sin registro en el panel): se quita.
        // Si tiene líneas, no se crea otro: sería un duplicado.
        $prev = $api->query($year, "SELECT CODALB FROM F_ALB WHERE PEDALB = '".$ph['TIPPCL'].'-'.str_pad((string) $code, 6, '0', STR_PAD_LEFT)."' AND ESTALB = 0 AND FECALB >= '".now('Europe/Madrid')->subDay()->format('Y-m-d')."' AND OB1ALB LIKE '%reado desde el panel%'");
        foreach ($prev as $pr) {
            $pc = (int) $pr['CODALB'];
            if (PanelAlbaran::where('year', $year)->where('albaran_code', $pc)->whereNull('removed_at')->exists()) {
                continue;
            }
            $hasLines = count($api->table($year, 'F_LAL', "CODLAL = $pc")) > 0;
            if ($hasLines) {
                throw new RuntimeException("Ya hay un albarán ($pc) de este pedido en FactuSOL que no terminó de registrarse. Revísalo antes de crear otro para no duplicarlo.");
            }
            $api->delete($year, 'F_ALB', "CODALB = $pc");
            Activity::log('albaran_quitado', "alb $pc (cabecera sin líneas de un intento anterior del pedido $code)");
        }

        // Lo recibido en el panel, limitado a lo que sigue pendiente en FactuSOL
        $rec = OrderLineReceipt::where('doc_id', $doc->id)->pluck('received', 'pos');
        $todo = [];
        foreach ($pl as $l) {
            $pos = (int) $l['POSLPC'];
            $pend = max(0.0, (float) $l['PENLPC']);
            $qty = min($pend, (float) ($rec[$pos] ?? 0));
            if ($qty > 0) {
                $todo[$pos] = ['row' => $l, 'qty' => $qty, 'pend' => $pend];
            }
        }
        if (! $todo) {
            throw new RuntimeException('No hay nada recibido pendiente de servir en este pedido.');
        }
        // Las líneas de texto del pedido (COBRADO, ENVIAR A, notas: sin artículo y sin cantidad) pasan también al albarán, en su sitio
        foreach ($pl as $l) {
            $pos = (int) $l['POSLPC'];
            if (! isset($todo[$pos]) && trim((string) ($l['ARTLPC'] ?? '')) === '' && abs((float) ($l['CANLPC'] ?? 0)) < 0.0001 && trim((string) ($l['DESLPC'] ?? '')) !== '') {
                $todo[$pos] = ['row' => $l, 'qty' => 0.0, 'pend' => max(0.0, (float) $l['PENLPC'])];
            }
        }
        ksort($todo);

        // Plantilla: último albarán
        $max = $api->query($year, 'SELECT MAX(CODALB) AS M FROM F_ALB');
        $last = (int) ($max[0]['M'] ?? 0);
        $tc = (int) ($api->query($year, 'SELECT MAX(CODLAL) AS M FROM F_LAL')[0]['M'] ?? 0) ?: $last; // último albarán con líneas
        $th = $tc ? ($api->table($year, 'F_ALB', "CODALB = $tc")[0] ?? null) : null;
        $tl = $tc ? ($api->table($year, 'F_LAL', "CODLAL = $tc")[0] ?? null) : null;
        if (! $th || ! $tl) {
            throw new RuntimeException('No hay un albarán anterior en FactuSOL que sirva de plantilla.');
        }
        $new = $last + 1;
        $tip = (string) $ph['TIPPCL'];

        // Líneas e importes
        $lines = [];
        $bases = [1 => 0.0, 2 => 0.0, 3 => 0.0];
        $pos = 0;
        foreach ($todo as $ppos => $t) {
            $src = $t['row'];
            $row = $tl;
            foreach ($src as $k => $v) {
                if (str_ends_with($k, 'LPC') && array_key_exists(substr($k, 0, -3).'LAL', $row)) {
                    $row[substr($k, 0, -3).'LAL'] = $v;
                }
            }
            $dto = (float) ($src['DT1LPC'] ?? 0);
            $tot = round($t['qty'] * (float) $src['PRELPC'] * (1 - $dto / 100), 2);
            $row['CODLAL'] = $new;
            $row['POSLAL'] = ++$pos;
            $row['CANLAL'] = $t['qty'];
            $row['TOTLAL'] = $tot;
            $row['DOCLAL'] = 'C';
            $row['DTPLAL'] = $tip;
            $row['DCOLAL'] = $code;
            $row['PIVLAL'] = (float) ($src['PIVLPC'] ?? 0) > 0 ? (float) $src['PIVLPC'] : 0;
            $row['TIVLAL'] = $row['PIVLAL'] > 0 ? round($t['qty'] * $row['PIVLAL'], 2) : 0;
            $lines[$ppos] = $row;
            $n = min(3, max(1, (int) ($src['IVALPC'] ?? 0) + 1));
            $bases[$n] += $tot;
        }
        $net = round(array_sum($bases), 2);

        // Cabecera
        $h = $th;
        foreach ($h as $k => $v) {
            if (preg_match('/^(NET|BAS|IIVA|IREC|IRET|IDTO|IPPA|IPOR|IFIN|PDTO|PPPA|PPOR|PFIN)\d?[A-Z]*ALB$|^TOTALB$/', $k) && is_numeric($v) && ! preg_match('/^(PIVA|PREC)/', $k)) {
                $h[$k] = 0;
            }
        }
        foreach (['OB1', 'OB2', 'REF', 'PED', 'PAS', 'TRZ', 'COM', 'TPO'] as $p) {
            if (array_key_exists($p.'ALB', $h)) {
                $h[$p.'ALB'] = '';
            }
        }
        foreach (self::HDR_COPY as $p) {
            if (array_key_exists($p.'PCL', $ph) && array_key_exists($p.'ALB', $h)) {
                $h[$p.'ALB'] = $ph[$p.'PCL'];
            }
        }
        $today = now('Europe/Madrid');
        $h['CODALB'] = $new;
        $h['TIPALB'] = $tip;
        $h['FECALB'] = $today->format('Y-m-d').'T00:00:00';
        $h['HORALB'] = '1900-01-01T'.$today->format('H:i:s');
        $h['ESTALB'] = 0;
        // La cabecera se copia del último albarán como plantilla: su estado de cobro, impresión, envío y traspaso NO se heredan
        foreach (['COBALB' => 0, 'EFEALB' => 0, 'CAMALB' => 0, 'EFSALB' => 0, 'EFVALB' => 0, 'ENVALB' => 0, 'TRAALB' => 0, 'IMPALB' => 'N'] as $ck => $cv) {
            if (array_key_exists($ck, $h)) {
                $h[$ck] = $cv;
            }
        }
        $h['REFALB'] = (string) ($ph['REFPCL'] ?? '');
        $h['PEDALB'] = $tip.'-'.str_pad((string) $code, 6, '0', STR_PAD_LEFT);
        $h['OB1ALB'] = 'Albarán creado desde el panel (pedido '.$code.')';
        $req = (int) ($ph['REQPCL'] ?? 0) === 1;
        $iva = 0.0;
        $rec2 = 0.0;
        foreach ($bases as $n => $b) {
            if ($b == 0.0) {
                continue;
            }
            $pi = (float) ($ph["PIVA{$n}PCL"] ?? 0);
            $pr = (float) ($ph["PREC{$n}PCL"] ?? 0);
            $h["NET{$n}ALB"] = round($b, 2);
            $h["BAS{$n}ALB"] = round($b, 2);
            $h["IIVA{$n}ALB"] = round($b * $pi / 100, 2);
            $h["IREC{$n}ALB"] = $req ? round($b * $pr / 100, 2) : 0;
            $iva += $h["IIVA{$n}ALB"];
            $rec2 += $h["IREC{$n}ALB"];
        }
        $total = round($net + $iva + $rec2, 2);
        $h['TOTALB'] = $total;

        $api->insert($year, 'F_ALB', $h);
        foreach ($lines as $row) {
            $api->insert($year, 'F_LAL', $row);
        }

        // Pedido: descontar lo servido y actualizar estado
        $allDone = true;
        foreach ($pl as $l) {
            $ppos = (int) $l['POSLPC'];
            $pend = max(0.0, (float) $l['PENLPC']);
            if (isset($todo[$ppos])) {
                $pend = round($pend - $todo[$ppos]['qty'], 4);
                $api->update($year, 'F_LPC', ['TIPLPC' => $tip, 'CODLPC' => $code, 'POSLPC' => $ppos, 'PENLPC' => $pend]);
            }
            if ($pend > 0.0001) {
                $allDone = false;
            }
        }
        $estado = $allDone ? 2 : 1;
        $api->update($year, 'F_PCL', ['TIPPCL' => $tip, 'CODPCL' => $code, 'ESTPCL' => $estado]);

        // Comprobación
        $chk = $api->table($year, 'F_ALB', "CODALB = $new")[0] ?? null;
        $nl = count($api->table($year, 'F_LAL', "CODLAL = $new"));
        if (! $chk || $nl !== count($lines)) {
            throw new RuntimeException("Albarán $new escrito, pero la comprobación no cuadra (cabecera ".($chk ? 'sí' : 'NO').", líneas $nl de ".count($lines).'). Revísalo en FactuSOL.');
        }

        // Copia local
        foreach ($todo as $ppos => $t) {
            FsDocLine::where('doc_id', $doc->id)->where('pos', $ppos)->update(['pending' => round($t['pend'] - $t['qty'], 4)]);
            OrderLineReceipt::where('doc_id', $doc->id)->where('pos', $ppos)->delete();
        }
        $doc->update(['status' => $estado]);
        PanelAlbaran::create([
            'year' => $year, 'albaran_code' => $new, 'pedido_code' => $code,
            'lines' => json_encode(array_map(fn ($t) => $t['qty'], $todo)), 'total' => $total, 'user_id' => auth()->id(),
        ]);
        Activity::log('albaran_desde_pedido', "alb $new ← pedido $code");

        unset($fsLock); // libera FactuSOL para el siguiente documento antes de refrescar la lista
        app()->terminating(fn () => $this->pull()); // la lista se refresca después de responder: el botón no espera a eso

        return ['code' => $new, 'lines' => count($lines), 'total' => $total, 'estado' => $estado, 'tpl' => $tc];
    }

    /** Albarán directo (venta sin pedido): se crea en FactuSOL a partir de un borrador del panel. */
    public function createFromQuote(\App\Models\Quote $quote): array
    {
        $fsLock = FsLock::hold('F_ALB');
        $quote->load(['customer', 'lines']);
        if ($quote->lines->isEmpty()) {
            throw new RuntimeException('El albarán no tiene líneas.');
        }
        $codcli = (int) $quote->customer->codcli;
        if ($codcli <= 0) {
            throw new RuntimeException('El cliente no existe en FactuSOL (es un cliente solo del panel).');
        }
        $api = new FactusolClient;
        $year = (int) date('Y');
        $terms = FsTerms::of($api, $year, $codcli);
        $cli = $terms['cli'];

        $max = $api->query($year, 'SELECT MAX(CODALB) AS M FROM F_ALB');
        $last = (int) ($max[0]['M'] ?? 0);
        $tc = (int) ($api->query($year, 'SELECT MAX(CODLAL) AS M FROM F_LAL')[0]['M'] ?? 0) ?: $last; // último albarán con líneas
        $th = $tc ? ($api->table($year, 'F_ALB', "CODALB = $tc")[0] ?? null) : null;
        $tl = $tc ? ($api->table($year, 'F_LAL', "CODLAL = $tc")[0] ?? null) : null;
        if (! $th || ! $tl) {
            throw new RuntimeException('No hay un albarán anterior en FactuSOL que sirva de plantilla.');
        }
        $new = $last + 1;

        $net = 0.0;
        $lines = [];
        $pos = 0;
        foreach ($quote->lines as $l) {
            $a = $l->art ? \App\Models\Article::where('codart', $l->art)->first() : null;
            $tot = round($l->qty * $l->price * (1 - $l->discount / 100), 2);
            $net += $tot;
            $row = $tl;
            $row['CODLAL'] = $new;
            $row['POSLAL'] = ++$pos;
            $row['ARTLAL'] = (string) ($l->art ?? '');
            $row['DESLAL'] = mb_substr((string) $l->description, 0, 100);
            $row['CANLAL'] = (float) $l->qty;
            $row['DT1LAL'] = (float) $l->discount;
            $row['DT2LAL'] = 0;
            $row['DT3LAL'] = 0;
            $row['PRELAL'] = (float) $l->price;
            $row['TOTLAL'] = $tot;
            $row['IVALAL'] = 0;
            $row['DOCLAL'] = '';
            $row['DTPLAL'] = '';
            $row['DCOLAL'] = 0;
            $row['COSLAL'] = $a ? (float) $a->cost : 0;
            $row['PIVLAL'] = 0;
            $row['TIVLAL'] = 0;
            foreach (['MEMLAL', 'EJELAL', 'CE1LAL', 'CE2LAL', 'IMALAL', 'SUMLAL'] as $k) {
                if (array_key_exists($k, $row)) {
                    $row[$k] = '';
                }
            }
            $lines[] = $row;
        }
        $net = round($net, 2);
        $pct = (float) ($th['PIVA1ALB'] ?? 21);
        $iva = round($net * $pct / 100, 2);
        $total = round($net + $iva, 2);

        $h = $th;
        foreach ($h as $k => $v) {
            if (preg_match('/^(NET|BAS|IIVA|IREC|IRET|IDTO|IPPA|IPOR|IFIN|PDTO|PPPA|PPOR|PFIN)\d?[A-Z]*ALB$|^TOTALB$/', $k) && is_numeric($v)) {
                $h[$k] = 0;
            }
        }
        foreach (['OB1', 'OB2', 'REF', 'PED', 'PAS', 'TRZ', 'COM', 'TPO'] as $p) {
            if (array_key_exists($p.'ALB', $h)) {
                $h[$p.'ALB'] = '';
            }
        }
        $today = now('Europe/Madrid');
        $h['CODALB'] = $new;
        $h['FECALB'] = $today->format('Y-m-d').'T00:00:00';
        $h['HORALB'] = '1900-01-01T'.$today->format('H:i:s');
        $h['ESTALB'] = 0;
        // La cabecera se copia del último albarán como plantilla: su estado de cobro, impresión, envío y traspaso NO se heredan
        foreach (['COBALB' => 0, 'EFEALB' => 0, 'CAMALB' => 0, 'EFSALB' => 0, 'EFVALB' => 0, 'ENVALB' => 0, 'TRAALB' => 0, 'IMPALB' => 'N'] as $ck => $cv) {
            if (array_key_exists($ck, $h)) {
                $h[$ck] = $cv;
            }
        }
        $h['CLIALB'] = $codcli;
        $h['CNOALB'] = (string) ($cli['NOFCLI'] ?? $quote->customer->displayName());
        $h['CDOALB'] = (string) ($cli['DOMCLI'] ?? '');
        $h['CPOALB'] = (string) ($cli['POBCLI'] ?? '');
        $h['CCPALB'] = (string) ($cli['CPOCLI'] ?? '');
        $h['CPRALB'] = (string) ($cli['PROCLI'] ?? '');
        $h['CNIALB'] = (string) ($cli['NIFCLI'] ?? '');
        $h['TELALB'] = (string) ($cli['TELCLI'] ?? '');
        $h['CEMALB'] = (string) ($cli['EMACLI'] ?? '');
        $h['FOPALB'] = $terms['fop'];
        $h['AGEALB'] = $terms['age'];
        $h['REQALB'] = 0;
        $h['TIVALB'] = 0;
        $h['REFALB'] = mb_substr((string) $quote->ref, 0, 20);
        $h['OB1ALB'] = 'Albarán creado desde el panel';
        $h['NET1ALB'] = $net;
        $h['BAS1ALB'] = $net;
        $h['IIVA1ALB'] = $iva;
        $h['TOTALB'] = $total;

        $api->insert($year, 'F_ALB', $h);
        foreach ($lines as $row) {
            $api->insert($year, 'F_LAL', $row);
        }
        $chk = $api->table($year, 'F_ALB', "CODALB = $new")[0] ?? null;
        $nl = count($api->table($year, 'F_LAL', "CODLAL = $new"));
        if (! $chk || $nl !== count($lines)) {
            throw new RuntimeException("Albarán $new escrito, pero la comprobación no cuadra (cabecera ".($chk ? 'sí' : 'NO').", líneas $nl de ".count($lines).'). Revísalo en FactuSOL.');
        }
        PanelAlbaran::create(['year' => $year, 'albaran_code' => $new, 'pedido_code' => 0, 'lines' => '[]', 'total' => $total, 'user_id' => auth()->id()]);
        Activity::log('albaran_directo', "alb $new ← {$quote->number}");

        $this->pull();

        return ['code' => $new, 'lines' => count($lines), 'total' => $total];
    }

    /**
     * Borra de FactuSOL un albarán creado por el panel que se ha quedado sin su registro en el panel
     * (p. ej. un «Quitar» que devolvió las líneas al pedido pero no llegó a borrar el albarán).
     * No toca el pedido: se usa cuando el pedido ya está servido por otro albarán.
     */
    public function removeOrphan(int $year, int $alb): void
    {
        $api = new FactusolClient;
        $h = $api->table($year, 'F_ALB', "CODALB = $alb")[0] ?? null;
        if (! $h) {
            throw new RuntimeException("El albarán $alb no existe en FactuSOL.");
        }
        if ((int) ($h['ESTALB'] ?? 0) !== 0) {
            throw new RuntimeException("El albarán $alb ya está facturado; no se borra.");
        }
        if (! str_contains((string) ($h['OB1ALB'] ?? ''), 'reado desde el panel')) {
            throw new RuntimeException("El albarán $alb no lo creó el panel; bórralo en FactuSOL.");
        }
        if (PanelAlbaran::where('year', $year)->where('albaran_code', $alb)->whereNull('removed_at')->exists()) {
            throw new RuntimeException("El albarán $alb sigue registrado en el panel: usa «Quitar» en su pedido.");
        }
        $api->delete($year, 'F_LAL', "CODLAL = $alb");
        $api->delete($year, 'F_ALB', "CODALB = $alb");
        if (count($api->table($year, 'F_ALB', "CODALB = $alb")) + count($api->table($year, 'F_LAL', "CODLAL = $alb"))) {
            throw new RuntimeException("No se ha borrado del todo el albarán $alb; revísalo en FactuSOL.");
        }
        $this->dropLocal($year, $alb);
        Activity::log('albaran_quitado', "alb $alb (suelto, sin registro en el panel; pedido sin tocar)");
    }

    /** Trae ya a la lista del panel el albarán (y el estado del pedido) que acabamos de tocar en FactuSOL. */
    private function dropLocal(int $year, int $alb): void
    {
        $d = FsDoc::where('type', 'albaran')->where('year', $year)->where('code', $alb)->first();
        if ($d) {
            FsDocLine::where('doc_id', $d->id)->delete();
            $d->delete();
        }
    }

    private function pull(): void
    {
        try {
            (new FactusolDocs)->quick(['albaran'], 10, true); // el pedido ya queda actualizado en el panel por el propio alta
        } catch (\Throwable $e) {
        }
    }

    /** Deshace un albarán creado por el panel: lo borra de FactuSOL y devuelve lo servido al pedido. */
    public function remove(PanelAlbaran $pa): void
    {
        if ($pa->removed_at) {
            throw new RuntimeException('Este albarán ya se quitó.');
        }
        $api = new FactusolClient;
        $year = (int) $pa->year;
        $alb = (int) $pa->albaran_code;
        $code = (int) $pa->pedido_code;
        $h = $api->table($year, 'F_ALB', "CODALB = $alb")[0] ?? null;
        if ($h && (int) ($h['ESTALB'] ?? 0) !== 0) {
            throw new RuntimeException("El albarán $alb ya está facturado; no se modifica. Debe anularse en FactuSOL.");
        }
        if ($h && ! str_contains((string) ($h['OB1ALB'] ?? ''), 'reado desde el panel')) {
            throw new RuntimeException("El albarán $alb no lo creó el panel; no lo borro.");
        }
        if ($code !== 0) {
            // El número puede haberse reutilizado en FactuSOL para otro cliente (el albarán original se borró allí): ese no se toca.
            $ped = $api->table($year, 'F_PCL', "CODPCL = $code")[0] ?? null;
            if (! $h || ($ped && (int) ($h['CLIALB'] ?? 0) !== (int) ($ped['CLIPCL'] ?? 0))) {
                $pa->update(['removed_at' => now()]);
                Activity::log('albaran_quitado', "alb $alb (pedido $code): ya no existía o es de otro cliente; solo se quita la marca del panel");
                throw new RuntimeException($h ? "El albarán $alb de FactuSOL es ahora de otro cliente ({$h['CNOALB']}): no lo borro. He quitado la marca de este pedido." : "El albarán $alb ya no existe en FactuSOL. He quitado la marca de este pedido.");
            }
        }
        if ($code === 0) { // albarán directo, sin pedido
            $api->delete($year, 'F_LAL', "CODLAL = $alb");
            $api->delete($year, 'F_ALB', "CODALB = $alb");
            if (count($api->table($year, 'F_ALB', "CODALB = $alb")) + count($api->table($year, 'F_LAL', "CODLAL = $alb"))) {
                throw new RuntimeException("No se ha borrado del todo el albarán $alb; revísalo en FactuSOL.");
            }
            $pa->update(['removed_at' => now()]);
            $this->dropLocal($year, $alb);
            Activity::log('albaran_quitado', "alb $alb (directo)");

            return;
        }
        $pl = $api->table($year, 'F_LPC', "CODLPC = $code");
        $tip = (string) ($pl[0]['TIPLPC'] ?? '1');
        $all = true;
        $back = $pa->linesArray();
        foreach ($pl as $l) {
            $ppos = (int) $l['POSLPC'];
            $pend = (float) $l['PENLPC'];
            if (isset($back[$ppos])) {
                $pend = round(min((float) $l['CANLPC'], $pend + (float) $back[$ppos]), 4);
                $api->update($year, 'F_LPC', ['TIPLPC' => $tip, 'CODLPC' => $code, 'POSLPC' => $ppos, 'PENLPC' => $pend]);
            }
            if ($pend < (float) $l['CANLPC'] - 0.0001) {
                $all = false;
            }
        }
        $served = ! $all; // si queda algo servido, parcial; si nada, pendiente
        $anyPending = collect($pl)->contains(fn ($l) => true);
        $api->delete($year, 'F_LAL', "CODLAL = $alb");
        $api->delete($year, 'F_ALB', "CODALB = $alb");
        $api->update($year, 'F_PCL', ['TIPPCL' => $tip, 'CODPCL' => $code, 'ESTPCL' => $served ? 1 : 0]);
        $left = count($api->table($year, 'F_ALB', "CODALB = $alb")) + count($api->table($year, 'F_LAL', "CODLAL = $alb"));
        if ($left) {
            throw new RuntimeException("No se ha borrado del todo el albarán $alb; revísalo en FactuSOL.");
        }
        $pa->update(['removed_at' => now()]);
        $fs = FsDoc::where('type', 'pedido')->where('year', $year)->where('code', $code)->first();
        if ($fs) {
            $fs->update(['status' => $served ? 1 : 0]);
            foreach ($back as $ppos => $q) {
                FsDocLine::where('doc_id', $fs->id)->where('pos', $ppos)->increment('pending', (float) $q);
            }
        }
        $this->dropLocal($year, $alb);
        Activity::log('albaran_quitado', "alb $alb de pedido $code");
    }

    /**
     * Quita un albarán hecho en FactuSOL (no desde el panel) que sirve un pedido: devuelve sus cantidades
     * a pendiente en las líneas del pedido (por artículo) y borra el albarán. Solo si no está facturado
     * y todas sus líneas vienen de ese pedido.
     */
    public function removeForeign(int $year, int $code, int $alb): void
    {
        $api = new FactusolClient;
        $h = $api->table($year, 'F_ALB', "CODALB = $alb")[0] ?? null;
        $ped = $api->table($year, 'F_PCL', "CODPCL = $code")[0] ?? null;
        if (! $h || ! $ped) {
            throw new RuntimeException("No encuentro el albarán $alb o el pedido $code en FactuSOL.");
        }
        if ((int) ($h['ESTALB'] ?? 0) !== 0) {
            throw new RuntimeException("El albarán $alb ya está facturado; no se toca.");
        }
        if ((int) ($h['CLIALB'] ?? 0) !== (int) ($ped['CLIPCL'] ?? -1)) {
            throw new RuntimeException("El albarán $alb es de otro cliente; no lo borro.");
        }
        $ll = $api->table($year, 'F_LAL', "CODLAL = $alb");
        if (! $ll) {
            throw new RuntimeException("El albarán $alb no tiene líneas.");
        }
        $pl = $api->table($year, 'F_LPC', "CODLPC = $code");
        usort($pl, fn ($a, $b) => (int) $a['POSLPC'] <=> (int) $b['POSLPC']);
        $tip = (string) ($pl[0]['TIPLPC'] ?? '1');
        $back = [];
        foreach ($ll as $l) {
            $art = trim((string) ($l['ARTLAL'] ?? ''));
            $q = (float) ($l['CANLAL'] ?? 0);
            if ($art === '' && abs($q) < 0.0001) {
                continue; // línea de texto
            }
            if (($l['DOCLAL'] ?? '') !== 'C' || (int) ($l['DCOLAL'] ?? 0) !== $code) {
                throw new RuntimeException("El albarán $alb tiene líneas que no vienen del pedido $code; bórralo en FactuSOL.");
            }
            $done = false;
            foreach ($pl as $p) {
                $pos = (int) $p['POSLPC'];
                $served = (float) $p['CANLPC'] - (float) $p['PENLPC'] - (float) ($back[$pos] ?? 0);
                if (trim((string) $p['ARTLPC']) === $art && $served >= $q - 0.0001) {
                    $back[$pos] = (float) ($back[$pos] ?? 0) + $q;
                    $done = true;
                    break;
                }
            }
            if (! $done) {
                throw new RuntimeException("No encuentro en el pedido $code la línea servida de $art ($q); bórralo en FactuSOL.");
            }
        }
        $any = false;
        foreach ($pl as $p) {
            $pos = (int) $p['POSLPC'];
            $pend = (float) $p['PENLPC'];
            if (isset($back[$pos])) {
                $pend = round(min((float) $p['CANLPC'], $pend + $back[$pos]), 4);
                $api->update($year, 'F_LPC', ['TIPLPC' => $tip, 'CODLPC' => $code, 'POSLPC' => $pos, 'PENLPC' => $pend]);
            }
            if ($pend < (float) $p['CANLPC'] - 0.0001) {
                $any = true;
            }
        }
        $api->delete($year, 'F_LAL', "CODLAL = $alb");
        $api->delete($year, 'F_ALB', "CODALB = $alb");
        $api->update($year, 'F_PCL', ['TIPPCL' => $tip, 'CODPCL' => $code, 'ESTPCL' => $any ? 1 : 0]);
        if (count($api->table($year, 'F_ALB', "CODALB = $alb")) + count($api->table($year, 'F_LAL', "CODLAL = $alb"))) {
            throw new RuntimeException("No se ha borrado del todo el albarán $alb; revísalo en FactuSOL.");
        }
        $fs = FsDoc::where('type', 'pedido')->where('year', $year)->where('code', $code)->first();
        if ($fs) {
            $fs->update(['status' => $any ? 1 : 0]);
            foreach ($back as $pos => $q) {
                FsDocLine::where('doc_id', $fs->id)->where('pos', $pos)->increment('pending', $q);
            }
        }
        $this->dropLocal($year, $alb);
        Activity::log('albaran_quitado', "alb $alb (hecho en FactuSOL) de pedido $code");
    }
}
