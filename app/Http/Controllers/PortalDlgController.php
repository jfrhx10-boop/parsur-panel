<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Services\DlgWorkshop;
use Illuminate\Http\Request;

/** Parsur Flota → «Mi taller»: las reparaciones que el taller DLG ha hecho a las máquinas del cliente. */
class PortalDlgController extends Controller
{
    private function pc(Request $r): Customer
    {
        return $r->attributes->get('portalCustomer');
    }

    public function index(Request $request)
    {
        $c = $this->pc($request);
        $data = null;
        $error = null;
        if ($c->dlg_share_at) {
            try {
                $data = DlgWorkshop::repairs($c);
            } catch (\Throwable) {
                $error = 'Ahora mismo no podemos conectar con el taller. Prueba en un rato.';
            }
        }

        return view('portal.workshop', compact('c', 'data', 'error'));
    }

    public function share(Request $request)
    {
        $c = $this->pc($request);
        $on = $request->boolean('on');
        $c->forceFill(['dlg_share_at' => $on ? now() : null])->save();

        return redirect('/portal/taller')->with('ok', $on ? 'Listo: tu taller DLG verá tus máquinas y avisos, y tú verás aquí sus reparaciones.' : 'Has dejado de compartir con el taller DLG.');
    }
}
