<?php

namespace App\Http\Controllers;

use App\Actions\Accounts\ExportAccountsAction;
use App\Actions\Accounts\IndexAccountsAction;
use App\Exceptions\ApiErrorException;
use App\Http\Requests\Accounts\ExportAccountRequest;
use App\Http\Requests\Accounts\IndexAccountRequest;
use App\Http\Requests\Accounts\StoreAccountRequest;
use App\Http\Requests\Accounts\UpdateAccountRequest;
use App\Http\Resources\Accounts\AccountCollection;
use App\Http\Resources\Accounts\AccountResource;
use App\Models\Account;
use App\Models\ApDisbursementBatch;
use App\Models\BankReconciliationRule;
use App\Models\BankStatementImport;
use App\Models\IntercompanyTransaction;
use Illuminate\Http\JsonResponse;

class AccountController extends Controller
{
    public function index(IndexAccountRequest $request, IndexAccountsAction $action): JsonResponse
    {
        $accounts = $action->execute($request);

        return (new AccountCollection($accounts))->response();
    }

    public function store(StoreAccountRequest $request): JsonResponse
    {
        $account = Account::create($request->validated());

        return (new AccountResource($account))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Account $account): JsonResponse
    {
        return (new AccountResource($account->load('parent')))->response();
    }

    public function update(UpdateAccountRequest $request, Account $account): JsonResponse
    {
        $account->update($request->validated());

        return (new AccountResource($account->load('parent')))->response();
    }

    public function destroy(Account $account): JsonResponse
    {
        if ($account->children()->count() > 0) {
            throw ApiErrorException::translated(422, 'account.has_child_accounts', 'account_api.has_child_accounts');
        }

        if ($account->journalLines()->count() > 0) {
            throw ApiErrorException::translated(422, 'account.has_journal_entries', 'account_api.has_journal_entries');
        }

        // FK ap_disbursement_batches.source_bank_account_id bersifat RESTRICT: tolak 422 in-use.
        if (ApDisbursementBatch::query()->where('source_bank_account_id', $account->id)->exists()) {
            throw ApiErrorException::translated(422, 'banking.account_in_use', 'banking.account_in_use');
        }

        if (IntercompanyTransaction::referencesMaster('account', (int) $account->id)) {
            throw ApiErrorException::translated(422, 'intercompany.in_use', 'intercompany.in_use');
        }

        // FK bank_statement_imports.bank_account_id bersifat RESTRICT: tolak 422 in-use, bukan 500.
        if (BankStatementImport::query()->where('bank_account_id', $account->id)->exists()) {
            throw ApiErrorException::translated(
                422,
                'account.has_bank_statement_imports',
                'bank_statement_import.account_has_statement_imports',
            );
        }

        // FK bank_reconciliation_rules.bank_account_id bersifat RESTRICT: tolak 422 in-use, bukan 500.
        if (BankReconciliationRule::query()->where('bank_account_id', $account->id)->exists()) {
            throw ApiErrorException::translated(
                422,
                'bank_reconciliation.account_in_use_by_rule',
                'bank_reconciliation.account_in_use_by_rule',
            );
        }

        $account->delete();

        return response()->json(null, 204);
    }

    public function export(ExportAccountRequest $request, ExportAccountsAction $action): JsonResponse
    {
        return $action->execute($request);
    }
}
