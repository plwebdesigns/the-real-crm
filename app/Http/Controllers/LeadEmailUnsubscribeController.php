<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use Illuminate\Contracts\View\View;

class LeadEmailUnsubscribeController extends Controller
{
    public function __invoke(string $lead): View
    {
        $model = Lead::withTrashed()->findOrFail($lead);

        if ($model->email_opt_out_at === null) {
            $model->forceFill([
                'email_opt_out_at' => now(),
            ])->saveQuietly();
        }

        return view('mail.unsubscribed', [
            'company' => config('app.company_name') ?: config('app.name'),
        ]);
    }
}
