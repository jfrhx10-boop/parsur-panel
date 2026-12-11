<?php

namespace App\Http\Controllers;

use App\Models\Suggestion;
use App\Services\GithubIssues;
use Illuminate\Http\Request;

class SuggestionsController extends Controller
{
    public function index()
    {
        self::flushPending();
        GithubIssues::refresh();

        return view('suggestions.index', [
            'items' => Suggestion::with('user')->orderByRaw("CASE status WHEN 'pregunta' THEN 0 WHEN 'nueva' THEN 1 WHEN 'en_curso' THEN 2 ELSE 3 END")->orderByDesc('id')->limit(200)->get(),
            'connected' => GithubIssues::configured(),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
            'section' => ['required', 'string', 'max:120'],
            'url' => ['nullable', 'string', 'max:500'],
        ]);
        $s = Suggestion::create($data + ['user_id' => auth()->id()]);
        $msg = 'Sugerencia enviada a Claude. Puedes ver cómo va en «Sugerencias».';
        if (GithubIssues::configured()) {
            try {
                GithubIssues::open($s);
            } catch (\Throwable $e) {
                $msg = 'Sugerencia guardada, pero no se ha podido mandar a GitHub ('.$e->getMessage().'). Se reenvía sola más tarde.';
            }
        } else {
            $msg = 'Sugerencia guardada. Falta conectar GitHub en Ajustes para que le llegue a Claude sola.';
        }
        if ($request->expectsJson()) {
            return response()->json(['ok' => true, 'msg' => $msg]);
        }

        return back()->with('ok', $msg);
    }

    public function reply(Request $request, Suggestion $suggestion)
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);
        if (! $suggestion->gh_issue) {
            return back()->withErrors(['body' => 'Esta sugerencia aún no ha llegado a GitHub.']);
        }
        try {
            GithubIssues::comment($suggestion, $data['body']);
        } catch (\Throwable $e) {
            return back()->withErrors(['body' => 'No se ha podido enviar: '.$e->getMessage()]);
        }

        return back()->with('ok', 'Respuesta enviada a Claude.');
    }

    /** Administración: cambiar el estado y dejar la respuesta de Claude cuando se trabaja sin GitHub. */
    public function setStatus(Request $request, Suggestion $suggestion)
    {
        abort_unless(auth()->user()->isAdmin(), 403);
        $data = $request->validate(['status' => ['required', 'in:'.implode(',', array_keys(Suggestion::STATUS))], 'reply' => ['nullable', 'string', 'max:5000']]);
        $suggestion->update(['status' => $data['status']] + (isset($data['reply']) ? ['reply' => $data['reply'], 'replied_at' => now()] : []));
        if ($request->expectsJson()) {
            return response()->json(['ok' => true]);
        }

        return back()->with('ok', 'Sugerencia actualizada.');
    }

    /** Reenvía a GitHub las sugerencias que se guardaron sin conexión. */
    public static function flushPending(): int
    {
        if (! GithubIssues::configured()) {
            return 0;
        }
        $n = 0;
        foreach (Suggestion::whereNull('gh_issue')->orderBy('id')->limit(20)->get() as $s) {
            try {
                GithubIssues::open($s);
                $n++;
            } catch (\Throwable) {
                break;
            }
        }

        return $n;
    }
}
