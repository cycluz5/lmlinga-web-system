{{--
    Resident Information — read-only (Admin User Management).
--}}
@extends('layouts.dashboard')

@section('title', 'Resident Information - LMLinga')

@php
    $resident = $demoResident ?? null;
    $isDisabled = ($resident['status'] ?? 'Active') === 'Disabled';
    $chipModifier = ! $isDisabled ? 'active' : (($resident['disabled_reason'] ?? '') === 'deceased' ? 'deceased' : 'disabled');
@endphp

@section('content')
    <div class="lml-ra-view">
        <div class="lml-ra-view__toolbar">
            <a
                href="{{ route('user-management.index', ['tab' => 'residents']) }}"
                class="lml-ra-view__back lml-focus-ring"
            >
                <i class="bi bi-arrow-left" aria-hidden="true"></i>
                <span>Back to Residents</span>
            </a>
        </div>

        @if (session('status'))
            <p class="lml-ra-view__toast" role="status" aria-live="polite">
                {{ session('status') }}
            </p>
        @endif

        <article class="lml-ra-view__card" aria-labelledby="lml-ra-view-title">
            @if (! $resident)
                <h1 id="lml-ra-view-title" class="lml-ra-view__title">Resident not found</h1>
                <p class="lml-ra-view__text">
                    The selected resident account could not be loaded.
                </p>
            @else
                <header class="lml-ra-view__header">
                    <span class="lml-ra-view__header-icon" aria-hidden="true">
                        <i class="bi bi-person-badge"></i>
                    </span>
                    <div>
                        <h1 id="lml-ra-view-title" class="lml-ra-view__title">
                            Resident Information
                        </h1>
                        <p class="lml-ra-view__subtitle">
                            Account profile for {{ $resident['name'] }}.
                        </p>
                    </div>
                </header>

                <dl class="lml-ra-view__summary">
                    <div class="lml-ra-view__field">
                        <dt>Resident Full Name</dt>
                        <dd>{{ $resident['name'] }}</dd>
                    </div>
                    <div class="lml-ra-view__field">
                        <dt>Email Address</dt>
                        <dd>{{ $resident['email'] ?? '—' }}</dd>
                    </div>
                    <div class="lml-ra-view__field">
                        <dt>Zone</dt>
                        <dd>{{ $resident['zone'] ?? '—' }}</dd>
                    </div>
                </dl>

                <section class="lml-ra-account" aria-labelledby="lml-ra-account-title">
                    <div class="lml-ra-account__head">
                        <h2 id="lml-ra-account-title" class="lml-ra-account__title">Account status</h2>
                        <span class="lml-ra-status lml-ra-status--{{ $chipModifier }}">{{ $resident['status_label'] ?? 'Active' }}</span>
                    </div>

                    @if ($isDisabled)
                        <p class="lml-ra-account__meta">
                            Disabled on {{ $resident['disabled_at'] ?? '—' }}@if (! empty($resident['disabled_reason_label'])) ({{ $resident['disabled_reason_label'] }})@endif.
                        </p>
                    @endif

                    @if ($errors->has('restore'))
                        <p class="lml-ra-account__error" role="alert">{{ $errors->first('restore') }}</p>
                    @endif
                    @if ($errors->has('reason') || $errors->has('note'))
                        <p class="lml-ra-account__error" role="alert">{{ $errors->first('reason') ?: $errors->first('note') }}</p>
                    @endif

                    @if ($isDisabled)
                        <form
                            method="post"
                            action="{{ route('user-management.residents.restore', ['id' => $resident['id']]) }}"
                            class="lml-ra-account__restore"
                        >
                            @csrf
                            <button type="submit" class="lml-ra-view__btn lml-ra-view__btn--back lml-focus-ring">
                                Restore account
                            </button>
                        </form>
                    @else
                        <details class="lml-ra-account__disclosure">
                            <summary class="lml-ra-view__btn lml-ra-view__btn--exit lml-focus-ring">Disable account</summary>
                            <form
                                method="post"
                                action="{{ route('user-management.residents.disable', ['id' => $resident['id']]) }}"
                                class="lml-ra-account__form"
                            >
                                @csrf
                                <label for="lml-ra-disable-reason">Reason</label>
                                <select id="lml-ra-disable-reason" name="reason" required>
                                    <option value="deceased">Account owner is deceased</option>
                                    <option value="admin">Other / admin decision</option>
                                </select>
                                <label for="lml-ra-disable-note">Note (optional)</label>
                                <textarea id="lml-ra-disable-note" name="note" rows="2" maxlength="255"></textarea>
                                <p class="lml-ra-account__meta">The resident will no longer be able to log in or receive notifications.</p>
                                <button type="submit" class="lml-ra-view__btn lml-ra-view__btn--exit lml-focus-ring">
                                    Disable account
                                </button>
                            </form>
                        </details>
                    @endif
                </section>
            @endif

            <div class="lml-ra-view__actions">
                <a
                    href="{{ route('user-management.index', ['tab' => 'residents']) }}"
                    class="lml-ra-view__btn lml-ra-view__btn--back lml-focus-ring"
                >
                    Back to Residents
                </a>
                <a
                    href="{{ route('dashboard') }}"
                    class="lml-ra-view__btn lml-ra-view__btn--exit"
                >
                    Exit
                </a>
            </div>
        </article>
    </div>
@endsection
