<?php

namespace App\Services\Rentals;

use App\Models\User;

/** Quem recebe os relatórios e de quem são os imóveis. */
class ReportRecipient
{
    public static function email(): ?string
    {
        return config('services.rentals.digest_email') ?: null;
    }

    public static function owner(): ?User
    {
        $email = config('services.alexa.owner_email');
        if ($email) {
            return User::where('email', $email)->first();
        }

        return User::whereHas('apartments')->orderBy('id')->first();
    }
}
