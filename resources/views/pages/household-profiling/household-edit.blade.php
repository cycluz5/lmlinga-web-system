{{--
    Household Profiling — Edit Household (DB-17 Phase 2A).
    Persists to households table; household_no can be corrected (online only).
--}}
@extends('layouts.dashboard')

@section('title', 'Edit Household - LMLinga')

@section('content')
    @php
        $persistable = $persistable ?? false;
        $householdSource = $householdSource ?? null;
        $householdValues = session()->hasOldInput()
            ? array_merge($householdValues ?? [], old())
            : ($householdValues ?? []);
    @endphp

    <div
        class="lml-hh-member-form"
        data-lml-hh-shell-form
        data-mode="edit"
        data-source="{{ $householdSource ?? 'none' }}"
    >
        <a
            href="{{ $demoHousehold ? route('household-profiling.view', ['householdNo' => $householdNo]) : route('household-profiling.index') }}"
            class="lml-hh-member-form__back lml-focus-ring"
        >
            <i class="bi bi-arrow-left" aria-hidden="true"></i>
            <span>Back to Household</span>
        </a>

        @if (! $persistable)
            <section class="lml-hh-member-form__not-found" aria-labelledby="lml-hh-shell-nf-title">
                <span class="lml-hh-member-form__not-found-icon" aria-hidden="true">
                    <i class="bi bi-house-x"></i>
                </span>
                <h2 id="lml-hh-shell-nf-title" class="lml-hh-member-form__not-found-title">
                    Household not found
                </h2>
                <p class="lml-hh-member-form__not-found-message">
                    No registered household matches <strong>{{ $householdNo }}</strong>.
                    Demo-only households cannot be edited here.
                </p>
                <a href="{{ route('household-profiling.index') }}" class="lml-hh-member-form__not-found-link lml-focus-ring">
                    Return to Household List
                </a>
            </section>
        @else
            <div class="lml-hh-member-form__card">
                <div class="lml-hh-member-form__titlebar">
                    <i class="bi bi-pencil-square" aria-hidden="true"></i>
                    <h2 class="lml-hh-member-form__title">Edit Household</h2>
                </div>

                <p class="lml-hh-member-form__context">
                    Editing household <strong>{{ $demoHousehold['displayNo'] ?? $householdNo }}</strong>.
                    Correct the number if it was entered wrongly. All members and records stay with this household,
                    and old links to the previous number redirect here. Changing the number needs an internet connection.
                </p>

                <p class="lml-hh-member-form__required-note">
                    Fields marked with <span aria-hidden="true">*</span><span class="visually-hidden">asterisk</span> are required.
                </p>

                @if ($errors->any())
                    <div class="lml-hh-member-form__summary" role="alert" tabindex="-1">
                        <p class="lml-hh-member-form__summary-text">
                            Please correct the highlighted fields before saving.
                        </p>
                        <ul class="lml-hh-member-form__summary-list">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <form
                    class="lml-hh-member-form__form"
                    method="post"
                    action="{{ route('household-profiling.update', ['householdNo' => $householdNo]) }}"
                    novalidate
                    data-hh-save-confirm
                    data-offline-operation="HOUSEHOLD_UPDATE"
                    @if (! empty($offlineHouseholdPk))
                        data-offline-parent-household-id="{{ $offlineHouseholdPk }}"
                    @endif
                    data-offline-parent-household-no="{{ $householdNo }}"
                    @if (! empty($offlineFieldHash))
                        data-offline-field-hash="{{ $offlineFieldHash }}"
                    @endif
                >
                    <p class="lml-offline-form-pending" data-lml-offline-form-pending hidden>Waiting to sync</p>
                    @csrf
                    @method('PUT')
                    @include('pages.household-profiling.partials.household-form-fields', [
                        'householdValues' => $householdValues,
                        'showHouseholdNo' => true,
                        'householdNoEditable' => ! \App\Support\NonResidentFamilyPlanningService::isSentinelHouseholdNo($householdNo),
                        'householdNoOfflineSkip' => true,
                        'householdNoOriginal' => $householdNo,
                        'lockOtherFields' => true,
                    ])

                    <div class="lml-hh-member-form__actions">
                        <a
                            href="{{ route('household-profiling.view', ['householdNo' => $householdNo]) }}"
                            class="lml-hh-member-form__btn lml-hh-member-form__btn--cancel lml-focus-ring"
                        >
                            Cancel
                        </a>
                        <button
                            type="submit"
                            class="lml-hh-member-form__btn lml-hh-member-form__btn--save lml-focus-ring"
                        >
                            Save
                        </button>
                    </div>
                </form>
            </div>

            <div class="lml-ra-modal" data-hh-save-modal hidden>
                <div class="lml-ra-modal__backdrop" data-hh-save-cancel></div>
                <div
                    class="lml-ra-modal__panel"
                    role="alertdialog"
                    aria-modal="true"
                    aria-labelledby="lml-hh-save-title"
                    aria-describedby="lml-hh-save-message"
                    tabindex="-1"
                    data-hh-save-panel
                >
                    <header class="lml-ra-modal__header">
                        <h2 id="lml-hh-save-title" class="lml-ra-modal__title">Save household changes?</h2>
                        <button type="button" class="lml-ra-modal__close lml-focus-ring" data-hh-save-cancel aria-label="Close">
                            <i class="bi bi-x-lg" aria-hidden="true"></i>
                        </button>
                    </header>
                    <div class="lml-ra-modal__body">
                        <p id="lml-hh-save-message" class="lml-ra-modal__message" data-hh-save-message>
                            The household information will be updated.
                        </p>
                        <div class="lml-ra-modal__warning" data-hh-save-number-warning hidden>
                            <p class="lml-ra-modal__warning-text">
                                The household number will change from
                                <strong data-hh-save-old></strong> to <strong data-hh-save-new></strong>.
                                Members and records stay with this household, and links to the old number redirect to the new one.
                            </p>
                        </div>
                    </div>
                    <div class="lml-ra-modal__actions">
                        <button type="button" class="lml-ra-modal__btn lml-ra-modal__btn--cancel lml-focus-ring" data-hh-save-cancel>
                            Cancel
                        </button>
                        <button type="button" class="lml-ra-modal__btn lml-ra-modal__btn--confirm lml-focus-ring" data-hh-save-confirm-btn>
                            Save Changes
                        </button>
                    </div>
                </div>
            </div>
        @endif
    </div>
@endsection
