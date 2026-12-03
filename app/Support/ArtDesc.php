<?php

namespace App\Support;

/** Descripciones de artículo: la referencia nunca se guarda en la descripción (ya va en su campo). */
class ArtDesc
{
    public static function clean(string $desc, string $codart): string
    {
        $d = trim(preg_replace('/\s+/u', ' ', $desc));
        $codart = trim($codart);
        if ($codart !== '') {
            $q = preg_quote($codart, '/');
            // la referencia suelta, entre paréntesis o con «REF.» delante
            $d = preg_replace('/\(?\s*(REF\.?\s*)?'.$q.'\s*\)?/iu', ' ', $d);
        }
        $d = trim(preg_replace(['/\(\s*\)/u', '/\s+/u'], ['', ' '], $d), " \t-·,");

        return mb_strtoupper($d);
    }
}
