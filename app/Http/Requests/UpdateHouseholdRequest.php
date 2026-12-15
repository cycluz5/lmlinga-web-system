<?php

namespace App\Http\Requests;

use App\Models\Household;
use App\Support\DemoCatalog;
use App\Support\HouseholdNumber;
use App\Support\NonResidentFamilyPlanningService;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;

class UpdateHouseholdRequest extends FormRequest
{
    use ValidatesHouseholdShell;

    public function authorize(): bool
    {
        return true;
    }

    private ?Household $correctable = null;

    private bool $correctableResolved = false;

    /**
     * The household whose number may be corrected: only on the online edit route
     * (route {householdNo}); offline queue payloads have no route, so no correction.
     * The Non-Resident placeholder household is never editable.
     */
    private function correctableHousehold(): ?Household
    {
        if ($this->correctableResolved) {
            return $this->correctable;
        }

        $this->correctableResolved = true;
        $routeNo = $this->route('householdNo');

        if (! is_string($routeNo) || $routeNo === '') {
            return null;
        }

        $household = Household::query()
            ->where('household_no', DemoCatalog::normalizeHouseholdNo($routeNo))
            ->first();

        if ($household === null || NonResidentFamilyPlanningService::isSentinelHouseholdNo($household->household_no)) {
            return null;
        }

        return $this->correctable = $household;
    }

    protected function prepareForValidation(): void
    {
        $this->prepareHouseholdShellForValidation(
            allowHouseholdNo: $this->correctableHousehold() !== null,
            householdNoOnlyIfSubmitted: true,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->householdShellRules(correctedHousehold: $this->correctableHousehold());
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return HouseholdNumber::validationMessages();
    }

    /**
     * Coordinates are a pair on update: neither, both valid, or both null/blank.
     * Omitted != clear (R02-B).
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $household = $this->correctableHousehold();
            if ($household !== null && $this->exists('household_no')) {
                $this->afterHouseholdNoAvailability($validator, $household->getKey());
            }

            $hasLatitude = $this->exists('latitude');
            $hasLongitude = $this->exists('longitude');

            if ($hasLatitude === $hasLongitude) {
                if (! $hasLatitude) {
                    return;
                }

                $latitudeEmpty = $this->coordinateValueIsEmpty($this->input('latitude'));
                $longitudeEmpty = $this->coordinateValueIsEmpty($this->input('longitude'));

                if ($latitudeEmpty === $longitudeEmpty) {
                    return;
                }

                $message = 'Latitude and longitude must both be set or both be cleared.';
                $validator->errors()->add('latitude', $message);
                $validator->errors()->add('longitude', $message);

                return;
            }

            $message = 'Latitude and longitude must be provided together.';
            if ($hasLatitude) {
                $validator->errors()->add('longitude', $message);
            } else {
                $validator->errors()->add('latitude', $message);
            }
        });
    }

    private function coordinateValueIsEmpty(mixed $value): bool
    {
        return $value === null || $value === '';
    }
}
