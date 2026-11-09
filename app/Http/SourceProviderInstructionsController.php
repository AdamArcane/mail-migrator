<?php

namespace App\Http;

use App\Support\SourceProviderInstructions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class SourceProviderInstructionsController
{
    public function fallback(): View
    {
        return view('imap-fallback-instructions', ['instructions' => SourceProviderInstructions::get('imap')]);
    }

    public function save(Request $request, string $provider): RedirectResponse
    {
        abort_unless(SourceProviderInstructions::validProvider($provider), 404);
        $input = $request->validate(['instructions' => ['nullable', 'string', 'max:'.SourceProviderInstructions::MAX_LENGTH]]);
        $markdown = $input['instructions'] ?? '';
        if (trim($markdown) === '') {
            DB::table('source_provider_instructions')->where('provider', $provider)->delete();
        } else {
            DB::table('source_provider_instructions')->upsert([[
                'provider' => $provider,
                'markdown' => $markdown, 'updated_at' => now(), 'created_at' => now(),
            ]], ['provider'], ['markdown', 'updated_at']);
        }
        return new RedirectResponse(SourceProviderInstructions::editRoute($provider), 303);
    }

    public function preview(Request $request): Response
    {
        $input = $request->validate(['instructions' => ['nullable', 'string', 'max:'.SourceProviderInstructions::MAX_LENGTH]]);
        return response(SourceProviderInstructions::render($input['instructions'] ?? null), 200,
            ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
}
