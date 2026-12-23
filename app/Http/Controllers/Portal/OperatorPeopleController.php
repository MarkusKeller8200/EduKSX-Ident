<?php

namespace App\Http\Controllers\Portal;

use App\Models\Account;
use App\Models\PortalOperator;
use App\Portal\OperatorAccess;
use App\Portal\PortalDates;
use App\Portal\PortalOperators;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/** Betreiberpersonen (#188): wer Zugang zum Betreiberbereich hat; vergeben mit zweiter Person, Regeln in {@see OperatorAccess}. */
final class OperatorPeopleController extends PortalController
{
    public function index(): Response
    {
        $me = (string) $this->context->account()->id;
        $server = PortalOperators::server();
        $accounts = Account::query()->whereIn('id', array_keys($server))->get()->keyBy('id');
        $rows = [];
        foreach ($server as $id => $code) {
            $rows[] = ['id' => null, 'person' => $accounts->has($id) ? self::name($accounts[$id]) : 'Konto nicht gefunden', 'code' => $code, 'state' => 'server', 'since' => null, 'by' => null, 'traits' => null, 'self' => $id === $me, 'own_request' => false];
        }
        $entries = PortalOperator::query()->with('account')->where(fn ($q) => $q->where('state', PortalOperator::ACTIVE)
            ->orWhere(fn ($q) => $q->where('state', PortalOperator::REQUESTED)->where('created_at', '>=', OperatorAccess::limit())))->orderBy('created_at')->get();
        foreach ($entries as $entry) {
            $requested = $entry->state === PortalOperator::REQUESTED;
            $rows[] = ['id' => $entry->id, 'person' => self::name($entry->account), 'code' => $entry->code, 'state' => $entry->state, 'since' => PortalDates::show($requested ? $entry->created_at : $entry->decided_at),
                'by' => $requested ? $entry->requested_operator : $entry->requested_operator.' und '.$entry->approved_operator,
                // woran sich ein Zweitkonto unter fremdem Namen erkennen lässt; nur für den Entscheid
                'traits' => $requested ? ($entry->account->email ?? 'ohne E-Mail-Adresse').', '.self::login($entry->account).', '.$entry->account_id.', Auftrag '.$entry->order_reference : null, 'self' => $entry->account_id === $me, 'own_request' => $entry->requested_by === $me];
        }
        $this->context->recordOperator('operator_access.list', null, ['count' => count($rows)]);

        return Inertia::render('operator/people', ['people' => $rows, 'second' => count(PortalOperators::able()) >= 2]);
    }

    public function store(Request $request, OperatorAccess $access): RedirectResponse
    {
        $data = $request->validate(['account' => ['required', 'string', 'max:254'], 'code' => ['required', 'string', 'max:40'], 'order' => OperatorController::order()],
            [...OperatorController::ORDER_MESSAGES, 'account.required' => 'Bitte das Konto angeben.', 'code.required' => 'Bitte ein Kürzel angeben.']);

        return $this->attempt('operator_access.requested', function () use ($data, $access): string {
            $account = OperatorController::account($data['account']);
            DB::transaction(fn () => $this->log('requested', $access->request($account, trim($data['code']), $data['order'], $this->context->account(), $this->context->operatorCode()), $data['order']));

            return 'Beantragt. Eine zweite Betreiberperson muss genehmigen.';
        });
    }

    public function act(Request $request, string $entry, string $action, OperatorAccess $access): RedirectResponse
    {
        $current = PortalOperator::query()->findOrFail($entry);
        $order = (string) $request->validate(['order' => OperatorController::order()], OperatorController::ORDER_MESSAGES)['order'];
        $self = $action === 'revoke' && $current->account_id === $this->context->account()->id;

        return $this->attempt("operator_access.{$action}", function () use ($current, $action, $order, $access): string {
            DB::transaction(function () use ($current, $action, $order, $access): void {
                $result = match ($action) {
                    'approve' => $access->approve($current, $this->context->account(), $this->context->operatorCode()),
                    'reject' => $access->reject($current),
                    default => $access->revoke($current),
                };
                $this->log(['approve' => 'approved', 'reject' => 'rejected', 'revoke' => 'revoked'][$action], $result, $order);
            });

            return match ($action) {
                'approve' => 'Genehmigt. Der Zugang gilt ab sofort.',
                'reject' => 'Antrag beendet.',
                default => 'Zugang entzogen. Er gilt ab sofort nicht mehr.',
            };
        }, $self ? route('portal.home') : null);
    }

    private function log(string $step, PortalOperator $entry, string $order): void
    {
        $this->context->recordOperator("operator_access.{$step}", null, ['entry_id' => $entry->id, 'account_id' => $entry->account_id, 'operator_code' => $entry->code, 'order' => $order]);
    }
}
