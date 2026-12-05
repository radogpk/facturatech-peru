<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Support\SupportMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** "Ver como el comercio" from the platform panel, and the way back. */
class SupportModeController extends Controller
{
    public function start(Request $request, int $id): RedirectResponse
    {
        $company = Company::findOrFail($id);
        $target = SupportMode::start($request, $request->user(), $company);
        if ($target === null) {
            return back()->with('error', "{$company->razon_social} todavía no tiene usuarios: no hay nada que ver.");
        }

        return redirect('/dashboard')->with('success', "Modo soporte: ves la cuenta de {$company->razon_social} como {$target->email}. Solo lectura, por ".SupportMode::MINUTES.' minutos.');
    }

    public function stop(Request $request): RedirectResponse
    {
        $user = $request->user();
        SupportMode::stop($request, $user);

        return redirect($user->is_platform_admin ? '/platform' : '/dashboard')->with('success', 'Saliste del modo soporte.');
    }
}
