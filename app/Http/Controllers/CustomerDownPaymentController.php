<?php

namespace App\Http\Controllers;

use App\Actions\CustomerDownPayments\CustomerDownPaymentAllocationWorkflowAction;
use App\Actions\CustomerDownPayments\CustomerDownPaymentWorkflowAction;
use App\Actions\CustomerDownPayments\IndexCustomerDownPaymentsAction;
use App\Actions\CustomerDownPayments\IndexEligibleInvoicesAction;
use App\Actions\CustomerDownPayments\SaveCustomerDownPaymentAction;
use App\Http\Controllers\Concerns\GuardsBranchReferences;
use App\Http\Controllers\Concerns\LoadsResourceRelations;
use App\Http\Requests\CustomerDownPayments\ApplyCustomerDownPaymentRequest;
use App\Http\Requests\CustomerDownPayments\IndexCustomerDownPaymentRequest;
use App\Http\Requests\CustomerDownPayments\IndexEligibleInvoiceRequest;
use App\Http\Requests\CustomerDownPayments\ReverseCustomerDownPaymentAllocationRequest;
use App\Http\Requests\CustomerDownPayments\StoreCustomerDownPaymentRequest;
use App\Http\Requests\CustomerDownPayments\UpdateCustomerDownPaymentRequest;
use App\Http\Requests\CustomerDownPayments\VoidCustomerDownPaymentRequest;
use App\Http\Resources\CustomerDownPayments\CustomerDownPaymentCollection;
use App\Http\Resources\CustomerDownPayments\CustomerDownPaymentResource;
use App\Http\Resources\CustomerDownPayments\EligibleInvoiceResource;
use App\Models\Customer;
use App\Models\CustomerDownPayment;
use App\Models\CustomerDownPaymentAllocation;
use App\Models\CustomerInvoice;
use App\Models\TaxGroup;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

/**
 * Uang muka pelanggan (#2096) dan pemakaiannya untuk faktur (#2097). Dokumen perusahaan lain dijawab 403
 * `company.scope_forbidden`, cabang lain 404; begitu juga faktur di payload. Akun bank tidak didaftarkan di
 * `payloadReferences()` karena bagan akun dipakai bersama semua perusahaan.
 */
class CustomerDownPaymentController extends Controller
{
    use GuardsBranchReferences;
    use LoadsResourceRelations;

    public function index(IndexCustomerDownPaymentRequest $request, IndexCustomerDownPaymentsAction $action): JsonResponse
    {
        $this->applyBranchScopeToQuery($request);

        return (new CustomerDownPaymentCollection($action->execute($request, $this->activeCompanyId($request))))->response();
    }

    public function store(StoreCustomerDownPaymentRequest $request, SaveCustomerDownPaymentAction $save): JsonResponse
    {
        $validated = $request->validated();
        $this->stampActiveCompany($request, $validated);
        $this->enforceBranchOnStore($validated);

        $downPayment = $save->create([...$validated, 'created_by' => Auth::id()]);

        return $this->downPaymentResponse($downPayment)->setStatusCode(201);
    }

    public function show(CustomerDownPayment $customerDownPayment): JsonResponse
    {
        $this->abortUnlessBranchInScope($customerDownPayment->branch_id);

        return $this->downPaymentResponse($customerDownPayment);
    }

    public function update(
        UpdateCustomerDownPaymentRequest $request,
        CustomerDownPayment $customerDownPayment,
        SaveCustomerDownPaymentAction $save,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($customerDownPayment->branch_id);

        $validated = $request->validated();
        $this->stripBranchIfScoped($validated);

        return $this->downPaymentResponse($save->update($customerDownPayment, $validated));
    }

    public function destroy(CustomerDownPayment $customerDownPayment, CustomerDownPaymentWorkflowAction $workflow): JsonResponse
    {
        $this->abortUnlessBranchInScope($customerDownPayment->branch_id);

        $workflow->delete($customerDownPayment);

        return response()->json(null, 204);
    }

    public function confirm(CustomerDownPayment $customerDownPayment, CustomerDownPaymentWorkflowAction $workflow): JsonResponse
    {
        $this->abortUnlessBranchInScope($customerDownPayment->branch_id);

        return $this->downPaymentResponse($workflow->confirm($customerDownPayment, Auth::id()));
    }

    public function void(
        VoidCustomerDownPaymentRequest $request,
        CustomerDownPayment $customerDownPayment,
        CustomerDownPaymentWorkflowAction $workflow,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($customerDownPayment->branch_id);

        return $this->downPaymentResponse(
            $workflow->void($customerDownPayment, $request->validated('void_reason'), Auth::id()),
        );
    }

    public function eligibleInvoices(
        IndexEligibleInvoiceRequest $request,
        CustomerDownPayment $customerDownPayment,
        IndexEligibleInvoicesAction $action,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($customerDownPayment->branch_id);

        return EligibleInvoiceResource::collection($action->execute(
            $customerDownPayment,
            $this->resolveBranchScope(null),
            $request->integer('per_page', 15),
        ))->response();
    }

    public function storeAllocation(
        ApplyCustomerDownPaymentRequest $request,
        CustomerDownPayment $customerDownPayment,
        CustomerDownPaymentAllocationWorkflowAction $workflow,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($customerDownPayment->branch_id);

        $workflow->apply(
            $customerDownPayment,
            $request->integer('customer_invoice_id'),
            $request->validated('amount'),
            $request->validated('application_date'),
            $request->validated('notes'),
            Auth::id(),
        );

        return $this->downPaymentResponse($customerDownPayment->refresh())->setStatusCode(201);
    }

    public function reverseAllocation(
        ReverseCustomerDownPaymentAllocationRequest $request,
        CustomerDownPayment $customerDownPayment,
        CustomerDownPaymentAllocation $allocation,
        CustomerDownPaymentAllocationWorkflowAction $workflow,
    ): JsonResponse {
        $this->abortUnlessBranchInScope($customerDownPayment->branch_id);

        $workflow->reverse($customerDownPayment, $allocation, $request->validated('reason'), Auth::id());

        return $this->downPaymentResponse($customerDownPayment->refresh());
    }

    protected function resourceRelations(): array
    {
        return [...CustomerDownPayment::RESOURCE_RELATIONS, ...CustomerDownPayment::ALLOCATION_RELATIONS];
    }

    protected function branchReferences(): array
    {
        return ['customer_invoice_id' => CustomerInvoice::class];
    }

    protected function payloadReferences(): array
    {
        return [
            'customer_id' => Customer::class,
            'tax_group_id' => TaxGroup::class,
            'customer_invoice_id' => CustomerInvoice::class,
        ];
    }

    private function downPaymentResponse(CustomerDownPayment $downPayment): JsonResponse
    {
        return (new CustomerDownPaymentResource($this->loadResourceRelations($downPayment)))->response();
    }
}
