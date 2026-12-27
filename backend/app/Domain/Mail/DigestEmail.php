<?php

namespace App\Domain\Mail;

use App\Domain\Digest\DigestTranslation;

/** A digest, rendered. The composer decides what is in it; this only dresses it. */
class DigestEmail
{
    /**
     * @param  array<string,mixed>  $digest
     * @param  list<array{title:string,body:string}>  $rollup
     * @return array{subject:string,html:string}
     */
    public static function compose(array $digest, array $rollup, ?string $workspace = null, ?string $locale = null): array
    {
        $locale = $locale === 'en' ? 'en' : 'ar';
        $digest = $locale === 'en' ? DigestTranslation::toEnglish($digest) : $digest;
        $html = view('emails.digest', [
            'locale' => $locale,
            'title' => $digest['title'],
            'digest' => $digest,
            'rollup' => $rollup,
            'workspace' => $workspace,
            // Each summary opens the page it is about: the day on the dashboard, the week and the month on the reports.
            'link' => rtrim((string) config('integrations.app_url'), '/').(string) ($digest['href'] ?? ''),
        ])->render();

        return ['subject' => (string) $digest['title'], 'html' => $html];
    }
}
