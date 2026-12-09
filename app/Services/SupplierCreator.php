<?php

namespace App\Services;

use App\Models\FsSupplier;
use RuntimeException;

/** Da de alta un proveedor en FactuSOL (F_PRO) partiendo del último proveedor como plantilla (solo sus ajustes generales). */
class SupplierCreator
{
    /** @param array{name:string,nif:string,address:string,city:string,postcode:string,province:string,phone:string,email:string} $d */
    public function create(array $d): array
    {
        $fsLock = FsLock::hold('F_PRO');
        $name = mb_strtoupper(trim($d['name']));
        $nif = strtoupper(preg_replace('/[\s\-\.]/', '', (string) $d['nif']));
        if ($name === '') {
            throw new RuntimeException('Falta el nombre fiscal del proveedor.');
        }
        $api = new FactusolClient;
        $year = (int) date('Y');
        if ($nif !== '') {
            $dup = $api->query($year, "SELECT CODPRO, NOFPRO FROM F_PRO WHERE NIFPRO = '".str_replace("'", "''", $nif)."'");
            if ($dup) {
                throw new RuntimeException('Ya existe en FactuSOL: proveedor '.$dup[0]['CODPRO'].' ('.$dup[0]['NOFPRO'].').');
            }
        }
        $max = $api->query($year, 'SELECT MAX(CODPRO) AS M FROM F_PRO');
        $last = (int) ($max[0]['M'] ?? 0);
        $t = $last ? ($api->table($year, 'F_PRO', "CODPRO = $last")[0] ?? null) : null;
        if (! $t) {
            throw new RuntimeException('No hay un proveedor anterior en FactuSOL que sirva de plantilla.');
        }
        $new = $last + 1;
        $now = now('Europe/Madrid');
        $h = $t;
        // De la plantilla no se copia ningún dato del otro proveedor: solo los ajustes generales.
        foreach (array_keys($h) as $k) {
            if (preg_match('/^(NIF|NOF|NOC|DOM|POB|CPO|PRO|TEL|FAX|MOV|EMA|WEB|OBS|BAN|ENT|OFI|DCO|CUE|IBA|SWI|BIC|PCO|CON|CTA)PRO$/', $k) && is_string($h[$k])) {
                $h[$k] = '';
            }
        }
        if (array_key_exists('FPAPRO', $h)) {
            $h['FPAPRO'] = (string) ($d['payment'] ?? '') ?: $h['FPAPRO'];
        }
        $h['CODPRO'] = $new;
        $h['NIFPRO'] = $nif;
        $h['NOFPRO'] = mb_substr($name, 0, 100);
        $h['NOCPRO'] = mb_substr(mb_strtoupper(trim((string) ($d['trade_name'] ?? ''))) ?: $name, 0, 100);
        $h['DOMPRO'] = mb_substr(mb_strtoupper(trim($d['address'])), 0, 100);
        $h['POBPRO'] = mb_strtoupper(trim($d['city']));
        $h['CPOPRO'] = mb_strtoupper(trim($d['postcode']));
        $h['PROPRO'] = mb_strtoupper(trim($d['province']));
        if (array_key_exists('TELPRO', $h)) {
            $h['TELPRO'] = trim($d['phone']);
        }
        if (array_key_exists('EMAPRO', $h)) {
            $h['EMAPRO'] = trim($d['email']);
        }
        foreach (['FALPRO', 'FUMPRO'] as $k) {
            if (array_key_exists($k, $h)) {
                $h[$k] = $now->format('Y-m-d').'T00:00:00';
            }
        }
        $api->insert($year, 'F_PRO', $h);
        $chk = $api->table($year, 'F_PRO', "CODPRO = $new")[0] ?? null;
        if (! $chk || ($chk['NOFPRO'] ?? '') !== $h['NOFPRO']) {
            throw new RuntimeException("Proveedor $new escrito, pero la comprobación no cuadra. Revísalo en FactuSOL.");
        }
        FsSupplier::updateOrCreate(['codpro' => $new], [
            'name' => $h['NOFPRO'], 'trade_name' => $h['NOCPRO'], 'nif' => $nif ?: null, 'phone' => $h['TELPRO'] ?? null, 'email' => $h['EMAPRO'] ?? null,
            'address' => $h['DOMPRO'] ?: null, 'city' => $h['POBPRO'] ?: null, 'postcode' => $h['CPOPRO'] ?: null, 'province' => $h['PROPRO'] ?: null, 'synced_at' => now(),
        ]);
        Activity::log('proveedor_creado', "proveedor $new $name");

        return ['code' => $new, 'name' => $name];
    }
}
