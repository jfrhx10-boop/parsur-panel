<?php

namespace App\Http\Controllers;

use App\Services\Activity;
use App\Models\Customer;
use App\Services\FactusolClient;
use Illuminate\Http\Request;

/**
 * Formas de pago de FactuSOL desde el panel (solo administradores):
 * crear una forma de pago, poner forma de pago y día de pago a un cliente
 * y cambiar la forma de pago de un albarán pendiente de facturar.
 */
class FsTermsController extends Controller
{
    private function year(): int
    {
        return (int) now('Europe/Madrid')->year;
    }

    /** Crea una forma de pago copiando la de «Transferencia» (código 2) como plantilla. */
    public function createFop(Request $request)
    {
        abort_unless(auth()->user()->isAdmin(), 403);
        $d = $request->validate(['desc' => ['required', 'string', 'max:40'], 'dias' => ['nullable', 'integer', 'min:0', 'max:365']]);
        $desc = trim($d['desc']);
        try {
            $api = new FactusolClient;
            $y = $this->year();
            $all = $api->query($y, 'SELECT CODFPA, DESFPA FROM F_FPA');
            foreach ($all as $f) {
                if (mb_strtoupper(trim((string) $f['DESFPA'])) === mb_strtoupper($desc)) {
                    return back()->with('ok', "La forma de pago «{$desc}» ya existe (código {$f['CODFPA']}).");
                }
            }
            $tpl = $api->record($y, 'F_FPA', "CODFPA = '2'");
            if (! $tpl) {
                throw new \RuntimeException('No encuentro la forma de pago 2 (Transferencia) para usarla de plantilla.');
            }
            $max = 0;
            foreach ($all as $f) {
                $max = max($max, (int) $f['CODFPA']);
            }
            $code = (string) ($max + 1);
            $row = $tpl;
            $row['CODFPA'] = $code;
            $row['DESFPA'] = mb_substr($desc, 0, 40);
            $row['DIA1FPA'] = (string) (int) ($d['dias'] ?? 0);
            $api->insert($y, 'F_FPA', $row);
            if (! $api->record($y, 'F_FPA', "CODFPA = '$code'")) {
                throw new \RuntimeException('FactuSOL no ha guardado la forma de pago.');
            }
        } catch (\Throwable $e) {
            return back()->withErrors(['fs' => $e->getMessage()]);
        }
        Activity::log('fop_creada', $code.' '.$desc);

        return back()->with('ok', "Forma de pago {$code} «{$desc}» creada en FactuSOL.");
    }

    /** Forma de pago, día fijo de pago y observaciones de un cliente. */
    public function customerTerms(Request $request, Customer $customer)
    {
        abort_unless(auth()->user()->isAdmin(), 403);
        $d = $request->validate([
            'fop' => ['required', 'string', 'max:3'], 'dia_pago' => ['nullable', 'integer', 'min:0', 'max:31'],
            'obs' => ['nullable', 'string', 'max:250'],
        ]);
        if (! $customer->codcli) {
            return back()->withErrors(['fs' => 'Este cliente no está en FactuSOL.']);
        }
        try {
            $api = new FactusolClient;
            $y = $this->year();
            $fop = trim($d['fop']);
            if (! $api->record($y, 'F_FPA', "CODFPA = '".addslashes($fop)."'")) {
                throw new \RuntimeException("La forma de pago $fop no existe.");
            }
            $cli = $api->record($y, 'F_CLI', 'CODCLI = '.(int) $customer->codcli);
            if (! $cli) {
                throw new \RuntimeException('No encuentro el cliente en FactuSOL.');
            }
            $upd = ['CODCLI' => (int) $customer->codcli, 'FPACLI' => $fop];
            if (isset($d['dia_pago'])) {
                $upd['DP1CLI'] = (int) $d['dia_pago'];
            }
            if (trim((string) ($d['obs'] ?? '')) !== '') {
                $old = trim((string) ($cli['OBSCLI'] ?? ''));
                $upd['OBSCLI'] = mb_substr(trim($old.($old !== '' ? "\r\n" : '').trim($d['obs'])), 0, 250);
            }
            $api->update($y, 'F_CLI', $upd);
        } catch (\Throwable $e) {
            return back()->withErrors(['fs' => 'FactuSOL no ha aceptado el cambio: '.$e->getMessage()]);
        }
        Activity::log('cliente_condiciones', (string) $customer->id);

        return back()->with('ok', 'Forma de pago del cliente guardada en FactuSOL.');
    }

    /** Cambia la forma de pago de un albarán que aún no está facturado. */
    public function albaranFop(Request $request, int $year, int $code)
    {
        abort_unless(auth()->user()->isAdmin(), 403);
        $d = $request->validate(['fop' => ['required', 'string', 'max:3']]);
        try {
            $api = new FactusolClient;
            $fop = trim($d['fop']);
            if (! $api->record($year, 'F_FPA', "CODFPA = '".addslashes($fop)."'")) {
                throw new \RuntimeException("La forma de pago $fop no existe.");
            }
            $alb = $api->record($year, 'F_ALB', "TIPALB = '1' AND CODALB = $code");
            if (! $alb) {
                throw new \RuntimeException("No encuentro el albarán $code.");
            }
            if ((int) ($alb['ESTALB'] ?? 0) !== 0) {
                throw new \RuntimeException("El albarán $code ya está facturado: cambia la forma de pago en la factura desde FactuSOL.");
            }
            $api->update($year, 'F_ALB', ['TIPALB' => 1, 'CODALB' => $code, 'FOPALB' => $fop]);
        } catch (\Throwable $e) {
            return back()->withErrors(['fs' => $e->getMessage()]);
        }
        Activity::log('albaran_fop', "$year/$code $fop");

        return back()->with('ok', "Forma de pago del albarán $code cambiada.");
    }
}
