<?php

namespace App\Access;

use App\Audit\OperatorLog;
use App\Models\Account;
use App\Models\FirstAdminRequest;
use App\Models\Invitation;
use App\Models\Organization;
use App\Models\RoleAssignment;
use App\Portal\OperatorAccess;
use App\Portal\PortalOperators;
use EduKSX\Core\Access\GuestAccess;
use EduKSX\Core\Access\GuestSession;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Erster Organisations-Admin (#36 T8; Rollenkonzept E25, E48, E54): Der Plattformbetrieb erfasst Auftragsreferenz,
 * vorgesehenes Konto und die von der Schule benannte bestätigende Stelle. Sie erhält Link und Einmalcode über getrennte
 * Kanäle (Baustein «Zugang ohne Konto» des Core); erst ihre Bestätigung macht die Zuweisung wirksam. Der Antrag gilt 14
 * Tage und lässt sich einmal entscheiden. Dasselbe gilt, wenn eine Organisation keinen wirksamen Organisations-Admin
 * mehr hat (E48), und für einen Antrag auf `org_admin`, den an der Schule niemand sonst genehmigen kann (#188). Ident verschickt nichts und kennt keine Adresse.
 */
final class FirstAdmin
{
    public const DAYS = 14;

    public const PURPOSE = 'ident.first_admin';

    public function __construct(private readonly RoleAssignments $assignments) {}

    /**
     * Antrag erfassen und Link ausstellen. Der Klartext steht nur in dieser Antwort.
     *
     * @return array{request: FirstAdminRequest, token: string}
     */
    public function create(Organization $organization, Account $account, string $function, string $channel, string $order, string $operator): array
    {
        return $this->issue($organization, $account, null, $function, $channel, $order, $operator);
    }

    /**
     * Offenen Antrag auf `org_admin` bestätigen lassen, wenn an der Schule niemand sonst genehmigen kann (#188). Der Betrieb
     * vermittelt nur Link und Code; er wählt die Person nicht aus und genehmigt nicht (E26).
     *
     * @return array{request: FirstAdminRequest, token: string}
     */
    public function createFor(RoleAssignment $assignment, string $function, string $channel, string $order, string $operator): array
    {
        return $this->issue($assignment->organization, $assignment->account, $assignment, $function, $channel, $order, $operator);
    }

    /** @return array{request: FirstAdminRequest, token: string} */
    private function issue(Organization $organization, Account $account, ?RoleAssignment $assignment, string $function, string $channel, string $order, string $operator): array
    {
        // gilt auch auf der Befehlszeile: Niemand vom Betrieb bringt sich selbst oder den eigenen Antrag voran
        $this->assertNotOwn($account, $assignment, $operator);
        $function = trim($function);
        if (preg_match('/^[\p{L}][\p{L} ()\/.-]{1,99}$/u', $function) !== 1) {
            $this->refuse('Die bestätigende Stelle als Funktion angeben, nie mit Namen (2–100 Zeichen), z. B. «Präsidium der Schulpflege».');
        }
        $this->assertChannel($channel);

        return DB::transaction(function () use ($organization, $account, $assignment, $function, $channel, $order, $operator): array {
            Organization::query()->whereKey($organization->id)->lockForUpdate()->first();
            $assignment === null ? $this->assignments->assertFirstAdmin($organization, $account) : $this->assignments->assertNeedsBody($assignment);
            if (self::personOf($account) === null) {
                $this->refuse('Zum Konto ist weder Name noch E-Mail-Adresse bekannt; die Schule könnte die Person nicht erkennen.');
            }
            if (FirstAdminRequest::pending()->where('organization_id', $organization->id)->exists()) {
                $this->refuse('Für diese Organisation ist schon ein Antrag offen; zuerst zurückziehen (withdraw).');
            }
            foreach (FirstAdminRequest::query()->where('organization_id', $organization->id)->where('state', FirstAdminRequest::OPEN)->get() as $old) {   // abgelaufen oder anders erledigt
                $this->close($old, FirstAdminRequest::EXPIRED, $operator);
            }
            $expires = Carbon::now()->addDays(self::DAYS);
            $access = GuestAccess::issue((string) $organization->id, self::PURPOSE, null, [], $expires, null, $channel, singleUse: true);
            $request = FirstAdminRequest::query()->create(['organization_id' => $organization->id, 'account_id' => $account->id, 'assignment_id' => $assignment?->id, 'confirming_function' => $function,
                'guest_access_id' => $access['id'], 'state' => FirstAdminRequest::OPEN, 'expires_at' => $expires, 'order_reference' => $order, 'operator' => $operator]);

            return ['request' => $request, 'token' => $access['token']];
        });
    }

    /**
     * Einmalcode für den zweiten Kanal; kurz gültig, darum erst ausstellen, wenn die Stelle bereit ist. Wer den Link ausgestellt
     * hat, stellt den Code nicht auch aus, sobald es zwei Betreiberpersonen gibt: Beides zusammen genügt für die Bestätigung.
     */
    public function code(FirstAdminRequest $request, string $channel, string $operator): string
    {
        $this->assertNotOwn($request->account, $request->assignment, $operator);
        if (OperatorLog::same($operator, $request->operator) && self::codeByOther($request)) {
            $this->refuse('Den Link haben Sie ausgestellt. Den Code stellt eine andere Betreiberperson aus.');
        }
        $this->assertChannel($channel);
        $linkChannel = DB::table('guest_accesses')->where('id', $request->guest_access_id)->value('link_channel');
        if ($linkChannel === $channel) {
            $this->refuse('Link und Code gehen über verschiedene Kanäle (E54).');
        }
        $code = $request->state !== FirstAdminRequest::OPEN || $request->guest_access_id === null ? null
            : GuestAccess::code((string) $request->organization_id, $request->guest_access_id, $channel);

        return $code ?? $this->refuse('Kein Code möglich: Antrag nicht mehr offen, Link schon benutzt oder gesperrt, oder der letzte Code ist keine Minute alt.');
    }

    /**
     * Gibt es ausser den Betroffenen mindestens zwei Betreiberpersonen? Dann kommen Link und Code von zwei verschiedenen. Wer eben
     * erst entzogen wurde, zählt mit: Sonst könnte eine Person die andere entziehen und danach beides ausstellen.
     */
    public static function codeByOther(FirstAdminRequest $request): bool
    {
        return count(array_diff_key(PortalOperators::able(), array_flip(self::involved($request->account, $request->assignment)))) + OperatorAccess::revokedLately() >= 2;
    }

    /** @return list<string> Konten, die vom Entscheid etwas haben */
    private static function involved(Account $account, ?RoleAssignment $assignment): array
    {
        return array_map(strtolower(...), array_values(array_filter([(string) $account->id, $assignment?->requested_by])));
    }

    private function assertNotOwn(Account $account, ?RoleAssignment $assignment, string $operator): void
    {
        foreach (self::involved($account, $assignment) as $id) {
            if (OperatorLog::same($operator, PortalOperators::all()[$id] ?? null)) {
                $this->refuse('Der Vorschlag betrifft Ihr eigenes Konto oder Ihren eigenen Antrag. Das übernimmt eine andere Person des Betriebs.');
            }
        }
    }

    /** Woran die Schule die vorgesehene Person erkennt: Name, sonst E-Mail-Adresse; gezeigt erst nach Link und Code. */
    public static function personOf(Account $account): ?string
    {
        foreach ([$account->display_name, $account->email] as $value) {
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    /**
     * Woran sich ein Zweitkonto unter fremdem Namen erkennen lässt: Adresse, Weg der Anmeldung und ob die Adresse zur Einladung
     * passte. Nur für die Entscheidung über eine Admin-Person.
     */
    public static function traits(Account $account, string $organizationId): string
    {
        $match = Invitation::query()->where('organization_id', $organizationId)->where('accepted_by', $account->id)->latest('decided_at')->value('address_match');

        return implode(', ', array_filter([$account->email ?? 'ohne E-Mail-Adresse', $account->edulog_tech_id !== null ? 'Anmeldung mit Edulog' : 'Anmeldung mit Konto bei Ident',
            match ($match) {
                Invitation::OTHER_ADDRESS => 'Achtung: andere Adresse als eingeladen',
                Invitation::UNVERIFIED_ADDRESS => 'Achtung: Adresse nicht bestätigt',
                default => null,
            }]));
    }

    /** Offener Antrag zur Sitzung der bestätigenden Stelle; null, wenn er nicht mehr entschieden werden kann. */
    public function forSession(?GuestSession $session): ?FirstAdminRequest
    {
        return $session === null || $session->purpose !== self::PURPOSE ? null
            : FirstAdminRequest::pending()->where('guest_access_id', $session->accessId)->where('organization_id', $session->organizationId)->first();
    }

    /** Entscheid der bestätigenden Stelle; die Bestätigung macht die Zuweisung in derselben Transaktion wirksam. */
    public function decide(FirstAdminRequest $request, bool $confirmed): ?RoleAssignment
    {
        return DB::transaction(function () use ($request, $confirmed): ?RoleAssignment {
            Organization::query()->whereKey($request->organization_id)->lockForUpdate()->first();
            $current = $this->open($request);
            $requested = $current->assignment;
            $assignment = match (true) {
                $requested === null => $confirmed ? $this->assignments->installFirstAdmin($current->organization, $current->account, $current->order_reference, OperatorLog::CONFIRMING) : null,
                $confirmed => $this->assignments->approveByBody($requested, $current->order_reference, OperatorLog::CONFIRMING),
                default => $this->assignments->reject($requested, $current->order_reference, OperatorLog::CONFIRMING),
            };
            $this->close($current, $confirmed ? FirstAdminRequest::CONFIRMED : FirstAdminRequest::REJECTED, OperatorLog::CONFIRMING, ['assignment_id' => $assignment?->id]);
            if ($confirmed) {
                $current->forceFill(['assignment_id' => $assignment?->id])->save();   // damit die Schule sieht, wer bestätigt hat
            }

            return $assignment;
        });
    }

    public function withdraw(FirstAdminRequest $request, string $operator): void
    {
        DB::transaction(function () use ($request, $operator): void {
            Organization::query()->whereKey($request->organization_id)->lockForUpdate()->first();
            $this->close($this->open($request, false), FirstAdminRequest::WITHDRAWN, $operator);
        });
    }

    /**
     * Täglich: abgelaufene Anträge verfallen (E54), entschiedene nach der Frist löschen.
     *
     * @return array{expired: int, deleted: int}
     */
    public function maintain(string $operator): array
    {
        $expired = 0;
        foreach (FirstAdminRequest::query()->where('state', FirstAdminRequest::OPEN)->where('expires_at', '<=', Carbon::now())->orderBy('id')->get() as $request) {
            DB::transaction(function () use ($request, $operator, &$expired): void {
                Organization::query()->whereKey($request->organization_id)->lockForUpdate()->first();
                $current = FirstAdminRequest::query()->whereKey($request->id)->where('state', FirstAdminRequest::OPEN)->first();
                if ($current !== null) {
                    $this->close($current, FirstAdminRequest::EXPIRED, $operator);
                    $expired++;
                }
            });
        }
        $limit = Carbon::now()->subYears(max(1, (int) config('ident.assignments.retention_years', 5)));

        return ['expired' => $expired, 'deleted' => (int) FirstAdminRequest::query()->where('decided_at', '<', $limit)->delete()];
    }

    private function open(FirstAdminRequest $request, bool $valid = true): FirstAdminRequest
    {
        $current = FirstAdminRequest::query()->whereKey($request->id)->where('state', FirstAdminRequest::OPEN)
            ->when($valid, fn ($q) => $q->where('expires_at', '>', Carbon::now()))->first();

        return $current ?? $this->refuse('Der Antrag ist nicht mehr offen.');
    }

    /** @param  array<string, mixed>  $details */
    private function close(FirstAdminRequest $request, string $state, string $operator, array $details = []): void
    {
        if ($request->guest_access_id !== null) {
            GuestAccess::revoke((string) $request->organization_id, $request->guest_access_id);   // Link, Code und Sitzung enden
        }
        $request->forceFill(['state' => $state, 'decided_at' => Carbon::now()])->save();
        OperatorLog::record($operator, "first_admin.{$state}", (string) $request->organization_id,
            array_filter(['request_id' => $request->id, 'order' => $request->order_reference, ...$details], fn ($value): bool => $value !== null));
    }

    private function assertChannel(string $channel): void
    {
        if (! in_array($channel, GuestAccess::CHANNELS, true)) {
            $this->refuse('Kanal: '.implode(', ', GuestAccess::CHANNELS).'.');
        }
    }

    private function refuse(string $detail): never
    {
        throw new ProblemException(422, 'invalid_first_admin', $detail);
    }
}
