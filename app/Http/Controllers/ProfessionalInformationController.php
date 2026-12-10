<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfessionalInformationRequest;
use App\Services\ProfessionalInformation;
use Illuminate\Http\RedirectResponse;

class ProfessionalInformationController extends Controller
{
    public function update(ProfessionalInformationRequest $request, ProfessionalInformation $information): RedirectResponse
    {
        $values = $request->validated();
        $information->submit($request->user(), $values['professional_title'] ?? null, $values['professional_credentials'] ?? null);

        return to_route('profile.edit')->with('status', 'professional-information-saved');
    }
}
