<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Enlace firmado entre DLG Gestión y el panel de Recambios Parsur (DLG Gestión, taller DLG Reparación de Maquinaria).
 * Cada servidor genera su propia pareja de claves (Ed25519); la privada no sale nunca de su servidor
 * y la pública se publica en /flota/clave. Cada petición va firmada y caduca a los 5 minutos.
 */
class FlotaLink
{
    public const PEER = 'https://dlgfacturacion.horiqo.com';

    private static function secretKey(): string
    {
        $sk = Setting::get('flota_sk');
        if (! $sk) {
            $kp = sodium_crypto_sign_keypair();
            $sk = base64_encode(sodium_crypto_sign_secretkey($kp));
            Setting::put('flota_sk', $sk);
        }

        return base64_decode($sk);
    }

    public static function publicKey(): string
    {
        return base64_encode(sodium_crypto_sign_publickey_from_secretkey(self::secretKey()));
    }

    private static function message(string $method, string $path, string $ts, string $body): string
    {
        return strtoupper($method)."\n".$path."\n".$ts."\n".hash('sha256', $body);
    }

    public static function call(string $path, array $payload, int $timeout = 25): array
    {
        $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
        $ts = (string) time();
        $sig = base64_encode(sodium_crypto_sign_detached(self::message('POST', $path, $ts, $body), self::secretKey()));
        $res = Http::timeout($timeout)->connectTimeout(8)->withHeaders(['X-Flota-Fecha' => $ts, 'X-Flota-Firma' => $sig, 'Accept' => 'application/json'])
            ->withBody($body, 'application/json')->post(self::PEER.$path);
        if (! $res->successful()) {
            throw new \RuntimeException('El taller DLG no responde ('.$res->status().').');
        }

        return (array) $res->json();
    }

    private static function peerKey(bool $fresh = false): ?string
    {
        if ($fresh) {
            Cache::forget('flota_peer_pk');
        }

        return Cache::remember('flota_peer_pk', 86400, function () {
            $r = Http::timeout(8)->get(self::PEER.'/flota/clave');

            return $r->successful() ? (string) ($r->json('clave') ?? '') : null;
        }) ?: null;
    }

    public static function verify(Request $r): bool
    {
        $ts = (string) $r->header('X-Flota-Fecha');
        $sig = base64_decode((string) $r->header('X-Flota-Firma'), true);
        if (! ctype_digit($ts) || abs(time() - (int) $ts) > 300 || ! $sig || strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return false;
        }
        $msg = self::message($r->method(), '/'.ltrim($r->path(), '/'), $ts, (string) $r->getContent());
        foreach ([false, true] as $fresh) {
            $pk = base64_decode((string) self::peerKey($fresh), true);
            if ($pk && strlen($pk) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES && sodium_crypto_sign_verify_detached($sig, $msg, $pk)) {
                // Cada firma vale una sola vez (evita que alguien repita una petición capturada)
                return Cache::add('flota_sig_'.sha1($sig), 1, 600);
            }
        }

        return false;
    }
}
