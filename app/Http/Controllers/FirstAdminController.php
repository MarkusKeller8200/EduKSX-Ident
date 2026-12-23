<?php

namespace App\Http\Controllers;

use App\Access\FirstAdmin;
use App\Access\RoleAssignments;
use App\Models\Account;
use App\Models\FirstAdminRequest;
use App\Portal\PortalDates;
use EduKSX\Core\Access\GuestAccess;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;

/**
 * Seite für die bestätigende Stelle der Schule (#36 T8, E54): Schlüssel aus dem Link und Einmalcode eingeben, Angaben
 * prüfen, bestätigen oder ablehnen. Ohne Sitzung und Cookies: Zwischen den Schritten trägt das Formular einen
 * verschlüsselten Verweis auf die Sitzung des Core-Bausteins. Der Schlüssel steht im Link nur hinter «#» und erreicht
 * so weder Protokolle noch fremde Seiten. Jeder Fehler beim Einlösen ergibt dieselbe Meldung.
 */
final class FirstAdminController
{
    private const INVALID = 'Link oder Code stimmt nicht oder gilt nicht mehr. Bitte melden Sie sich beim Plattformbetrieb.';

    public function show(): Response
    {
        return $this->page(['step' => 'enter']);
    }

    public function redeem(Request $request, FirstAdmin $first): Response
    {
        $token = $request->input('key');
        $code = $request->input('code');
        $session = is_string($token) && is_string($code) ? GuestAccess::redeem(trim($token), $code) : null;
        $open = $first->forSession($session);
        if ($session === null || $open === null) {
            return $this->page(['step' => 'enter', 'error' => self::INVALID], 422);
        }

        return $this->decision($open, Crypt::encryptString($session->id));
    }

    public function decide(Request $request, FirstAdmin $first): Response
    {
        $ticket = $request->input('ticket');
        try {
            $sessionId = is_string($ticket) ? Crypt::decryptString($ticket) : '';
        } catch (DecryptException) {
            $sessionId = '';
        }
        $open = $first->forSession(GuestAccess::session($sessionId));
        if ($open === null || ! is_string($ticket)) {
            return $this->page(['step' => 'enter', 'error' => self::INVALID], 422);
        }
        $decision = $request->input('decision');
        if ($decision === 'confirm' && ! $request->boolean('independent')) {
            return $this->decision($open, $ticket, 'Bitte bestätigen Sie, dass Sie nicht selbst die vorgesehene oder die beantragende Person sind.', 422);
        }
        if (! in_array($decision, ['confirm', 'reject'], true)) {
            return $this->decision($open, $ticket, 'Bitte wählen Sie Bestätigen oder Ablehnen.', 422);
        }
        try {
            $assignment = $first->decide($open, $decision === 'confirm');
        } catch (ProblemException) {
            return $this->page(['step' => 'done', 'result' => 'failed'], 409);   // Stand hat sich geändert; Einzelheiten kennt der Betrieb
        }

        return $this->page(['step' => 'done', 'result' => $decision === 'confirm' ? 'confirmed' : 'rejected', 'from' => $assignment !== null && $assignment->valid_from > now() ? self::date($assignment->valid_from) : null]);
    }

    private function decision(FirstAdminRequest $open, string $ticket, ?string $error = null, int $status = 200): Response
    {
        return $this->page(['step' => 'decide', 'ticket' => $ticket, 'organization' => $open->organization->name, 'order' => $open->order_reference,
            'function' => $open->confirming_function, 'requestedBy' => $this->requester($open), 'person' => FirstAdmin::personOf($open->account) ?? 'nicht mehr bekannt, bitte ablehnen',
            'traits' => FirstAdmin::traits($open->account, (string) $open->organization_id), 'period' => $this->period($open),
            'involved' => $open->assignment !== null && app(RoleAssignments::class)->bodyInvolved($open->assignment), 'error' => $error], $status);
    }

    private function period(FirstAdminRequest $open): string
    {
        $assignment = $open->assignment;
        $from = $assignment !== null && $assignment->valid_from > now() ? 'ab '.self::date($assignment->valid_from) : 'ab sofort';

        return $from.($assignment?->valid_until === null ? ', unbefristet' : ' bis und mit '.self::date($assignment->valid_until->copy()->subSecond()));
    }

    private static function date(\DateTimeInterface $at): string
    {
        return Carbon::instance($at)->setTimezone(PortalDates::ZONE)->format('d.m.Y');
    }

    /** Wer die Admin-Person beantragt hat; null bei der Erstbesetzung durch den Betrieb. */
    private function requester(FirstAdminRequest $open): ?string
    {
        $id = $open->assignment?->requested_by;
        $account = $id === null ? null : Account::query()->find($id);

        return $account === null ? null : FirstAdmin::personOf($account);
    }

    /** @param  array<string, mixed>  $data */
    private function page(array $data, int $status = 200): Response
    {
        return response()->view('first-admin', [...['error' => null], ...$data], $status)
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }
}
