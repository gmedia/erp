<?php

namespace App\Http\Controllers;

use App\Actions\Customers\ExportCustomersAction;
use App\Actions\Customers\ImportCustomersAction;
use App\Actions\Customers\IndexCustomersAction;
use App\Actions\Imports\DownloadImportTemplateAction;
use App\Actions\Uploads\ConsumeImportSpreadsheetAction;
use App\Domain\Customers\CustomerFilterService;
use App\DTOs\Customers\UpdateCustomerData;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Concerns\PersistsCustomFieldValues;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Concerns\ValidatesCustomFields;
use App\Http\Requests\Customers\ExportCustomerRequest;
use App\Http\Requests\Customers\ImportCustomerRequest;
use App\Http\Requests\Customers\IndexCustomerRequest;
use App\Http\Requests\Customers\StoreCustomerRequest;
use App\Http\Requests\Customers\UpdateCustomerRequest;
use App\Http\Resources\Customers\CustomerCollection;
use App\Http\Resources\Customers\CustomerResource;
use App\Imports\CustomerImport;
use App\Models\ArReceipt;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\CustomerDownPayment;
use App\Models\CustomerInvoice;
use App\Models\PortalAccount;
use App\Models\SalesOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Controller for customer management operations.
 *
 * Handles CRUD operations for customers.
 */
class CustomerController extends Controller
{
    use PersistsCustomFieldValues;
    use ResolvesCompanyScope;

    /**
     * Display a listing of the customers with filtering and sorting.
     *
     * Supports pagination, search, advanced filters (branch, customer_type, status), and sorting.
     */
    public function index(IndexCustomerRequest $request): JsonResponse
    {
        $customers = (new IndexCustomersAction(app(CustomerFilterService::class)))->execute($request, $this->activeCompanyId($request));

        return (new CustomerCollection($customers))->response();
    }

    /**
     * Store a newly created customer in storage.
     */
    public function store(StoreCustomerRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $customFields = ValidatesCustomFields::extractCustomFields($validated);
        $companyId = $this->stampActiveCompany($request, $validated);

        $customer = DB::transaction(function () use ($request, $validated, $customFields, $companyId): Customer {
            $customer = Customer::create($validated);
            $this->persistCustomFields($request, $customFields, 'customers', $customer->id, $companyId);

            return $customer;
        });

        return (new CustomerResource($customer))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Display the specified customer.
     */
    public function show(Customer $customer): JsonResponse
    {
        $customer->load(['branch', 'category']);

        return (new CustomerResource($customer))->response();
    }

    /**
     * Update the specified customer in storage.
     */
    public function update(UpdateCustomerRequest $request, Customer $customer): JsonResponse
    {
        $validated = $request->validated();
        $customFields = ValidatesCustomFields::extractCustomFields($validated);
        $dto = UpdateCustomerData::fromArray($validated);

        $companyId = $this->activeCompanyId($request);

        DB::transaction(function () use ($request, $customer, $dto, $customFields, $companyId): void {
            $customer->update($dto->toArray());
            $this->persistCustomFields($request, $customFields, 'customers', $customer->id, $companyId);
        });

        return (new CustomerResource($customer))->response();
    }

    /**
     * Remove the specified customer from storage.
     */
    public function destroy(Customer $customer): JsonResponse
    {
        // FK portal_accounts.customer_id bersifat RESTRICT: tolak dengan 422 in-use, bukan 500.
        if (PortalAccount::query()->where('customer_id', $customer->id)->exists()) {
            throw ApiErrorException::translated(422, 'customer.has_portal_accounts', 'customer.cannot_delete_has_portal_accounts');
        }

        // Dokumen utama pelanggan memakai FK customer_id RESTRICT: tolak 422 in-use, bukan 500.
        $hasTransactions = CustomerInvoice::query()->where('customer_id', $customer->id)->exists()
            || ArReceipt::query()->where('customer_id', $customer->id)->exists()
            || CustomerDownPayment::query()->where('customer_id', $customer->id)->exists()
            || SalesOrder::query()->where('customer_id', $customer->id)->exists()
            || CreditNote::query()->where('customer_id', $customer->id)->exists();

        if ($hasTransactions) {
            throw ApiErrorException::translated(422, 'customer.in_use', 'customer.cannot_delete_in_use');
        }

        // Tabel ber-FK RESTRICT lain tetap dijawab 422 lewat fallback di destroyModel.
        return $this->destroyModel($customer, 'customer.in_use', 'customer.cannot_delete_in_use');
    }

    /**
     * Export customers to Excel.
     */
    public function export(ExportCustomerRequest $request, ExportCustomersAction $action): JsonResponse
    {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }

    /**
     * Import customers from an Excel or CSV file. Existing customers are never overwritten.
     */
    public function import(
        ImportCustomerRequest $request,
        ConsumeImportSpreadsheetAction $consume,
        ImportCustomersAction $action,
    ): JsonResponse {
        $companyId = $this->activeCompanyId($request);

        return response()->json($consume->executeFromRequest(
            $request,
            fn (UploadedFile $file): array => $action->execute($file, $companyId),
        ));
    }

    /**
     * Download the blank Excel template for {@see import()}.
     */
    public function importTemplate(DownloadImportTemplateAction $action): Response
    {
        return $action->execute(CustomerImport::class, 'customers-import-template.xlsx');
    }
}
