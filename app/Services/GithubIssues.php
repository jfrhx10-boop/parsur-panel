<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\Suggestion;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Puente de las sugerencias con Claude: cada sugerencia se abre como «issue» en el repositorio
 * privado del panel (etiqueta «sugerencia»). Claude las lee, hace el cambio, contesta en la issue
 * y la cierra; el panel lee de vuelta el estado y la respuesta.
 */
class GithubIssues
{
    public const LABEL = 'sugerencia';

    public static function repo(): string
    {
        return (string) Setting::get('gh_repo', 'jfrhx10-boop/parsur-panel');
    }

    public static function configured(): bool
    {
        return Setting::get('gh_token') !== null;
    }

    private static function http(?string $token = null)
    {
        return Http::withToken($token ?? (string) Setting::get('gh_token'))
            ->withHeaders(['Accept' => 'application/vnd.github+json', 'X-GitHub-Api-Version' => '2022-11-28', 'User-Agent' => 'parsur-panel'])
            ->timeout(15)->baseUrl('https://api.github.com/repos/'.self::repo());
    }

    /** Comprueba que el token puede leer y escribir issues del repositorio. */
    public static function ping(string $token): string
    {
        $r = self::http($token)->get('');
        if ($r->status() === 401) {
            throw new \RuntimeException('GitHub no acepta el token (¿caducado o mal copiado?).');
        }
        if (! $r->successful()) {
            throw new \RuntimeException('El token no tiene acceso al repositorio '.self::repo().' (error '.$r->status().').');
        }
        $i = self::http($token)->get('issues', ['per_page' => 1]);
        if (! $i->successful()) {
            throw new \RuntimeException('El token no puede leer las issues: dale permiso «Issues: Read and write».');
        }

        return (string) $r->json('full_name');
    }

    public static function open(Suggestion $s): void
    {
        $who = $s->user?->name ?? 'Panel';
        $body = "**Sección:** {$s->section}\n**Página:** ".($s->url ?: '—')."\n**De:** {$who}\n**Fecha:** ".$s->created_at->timezone('Europe/Madrid')->format('d/m/Y H:i')
            ."\n\n---\n\n".$s->body."\n\n<!-- panel-suggestion:{$s->id} -->";
        $r = self::http()->post('issues', [
            'title' => '['.$s->section.'] '.mb_strimwidth(preg_replace('/\s+/', ' ', $s->body), 0, 70, '…'),
            'body' => $body,
            'labels' => [self::LABEL],
        ]);
        if (! $r->successful()) {
            throw new \RuntimeException('GitHub: '.$r->status().' '.mb_substr($r->body(), 0, 200));
        }
        $s->update(['gh_issue' => (int) $r->json('number')]);
    }

    public static function comment(Suggestion $s, string $text): void
    {
        $who = auth()->user()?->name ?? 'Panel';
        $r = self::http()->post('issues/'.$s->gh_issue.'/comments', ['body' => "**Respuesta de {$who} desde el panel:**\n\n".$text]);
        if (! $r->successful()) {
            throw new \RuntimeException('GitHub: '.$r->status());
        }
        // Vuelve a la cola de Claude
        self::http()->delete('issues/'.$s->gh_issue.'/labels/pregunta');
        if ($s->status !== 'nueva') {
            self::http()->patch('issues/'.$s->gh_issue, ['state' => 'open']);
        }
        $s->update(['status' => 'nueva', 'gh_comments' => $s->gh_comments + 1]);
    }

    /** Trae de GitHub el estado y la última respuesta de Claude (como mucho una vez por minuto). */
    public static function refresh(): void
    {
        if (! self::configured() || Cache::has('gh:refreshed')) {
            return;
        }
        Cache::put('gh:refreshed', 1, 60);
        try {
            $r = self::http()->get('issues', ['labels' => self::LABEL, 'state' => 'all', 'per_page' => 100, 'sort' => 'updated']);
            if (! $r->successful()) {
                return;
            }
            $byNum = collect($r->json())->keyBy('number');
            foreach (Suggestion::whereNotNull('gh_issue')->get() as $s) {
                $i = $byNum->get($s->gh_issue);
                if (! $i) {
                    continue;
                }
                $labels = collect($i['labels'] ?? [])->pluck('name');
                $status = $i['state'] === 'closed'
                    ? ($labels->contains('descartada') ? 'descartada' : 'hecha')
                    : ($labels->contains('pregunta') ? 'pregunta' : ($labels->contains('en-curso') ? 'en_curso' : 'nueva'));
                $upd = ['status' => $status];
                if ((int) $i['comments'] !== (int) $s->gh_comments) {
                    $c = self::http()->get('issues/'.$s->gh_issue.'/comments', ['per_page' => 100]);
                    if ($c->successful()) {
                        $last = collect($c->json())->reject(fn ($x) => str_starts_with((string) $x['body'], '**Respuesta de '))->last();
                        if ($last) {
                            $upd['reply'] = trim((string) $last['body']);
                            $upd['replied_at'] = \Illuminate\Support\Carbon::parse($last['created_at']);
                        }
                        $upd['gh_comments'] = (int) $i['comments'];
                    }
                }
                $s->update($upd);
            }
        } catch (\Throwable) {
            // sin conexión con GitHub: se queda lo que había
        }
    }
}
