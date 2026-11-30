<?php

namespace NewSolari\Core\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Base Form Request for API endpoints
 *
 * Provides consistent validation error response format matching the API standard:
 * - value: boolean indicating success/failure
 * - result: error message or data
 * - code: HTTP status code
 * - errors: validation errors (optional)
 */
abstract class BaseApiFormRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     * Authorization is handled in the controller via plugin permission checks.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * The partition this request works in, resolved like BaseController::getPartitionId()
     * (PartitionContext: the middleware-validated attribute, else the partition headers' single
     * value), then the user's home partition. For partition-scoped rules, e.g.
     * Rule::exists('tags', 'record_id')->where('partition_id', $this->currentPartitionId()).
     *
     * The user is read through the contract (getPartitionId()): `->partition_id` is null on any
     * implementer that is not the Eloquent model, which made such a rule match no partition.
     */
    protected function currentPartitionId(): ?string
    {
        $partitionId = \NewSolari\Core\Http\PartitionContext::current($this);
        if ($partitionId !== null && $partitionId !== '') {
            return $partitionId;
        }
        $user = $this->attributes->get('authenticated_user');

        return $user instanceof \NewSolari\Core\Contracts\IdentityUserContract ? $user->getPartitionId() : null;
    }

    /**
     * Handle a failed validation attempt.
     * Returns JSON response matching the API standard format.
     *
     * @return void
     *
     * @throws \Illuminate\Http\Exceptions\HttpResponseException
     */
    protected function failedValidation(Validator $validator)
    {
        $errors = $validator->errors();
        $firstError = $errors->first();

        throw new HttpResponseException(response()->json([
            'value' => false,
            'result' => 'Validation failed: '.$firstError,
            'code' => 422,
            'errors' => $errors,
        ], 422));
    }
}
