{{--
    Once-per-calendar-year Risk Assessment flag.
    Expects $yearly = RiskAssessmentService::yearlyStatusForResident(...) or null.
    Renders nothing for members under 19 / without a persisted resident.
--}}
@php
    $yearly = $yearly ?? null;
    $flagKind = null;
    if (is_array($yearly) && ($yearly['eligible'] ?? false)) {
        $flagKind = ($yearly['assessedThisYear'] ?? false)
            ? 'done'
            : (($yearly['lastAssessedAt'] ?? null) === null ? 'never' : 'due');
    }
    $flagDate = ! empty($yearly['lastAssessedAt'] ?? null)
        ? \App\Support\DisplayDate::format($yearly['lastAssessedAt'])
        : '';
@endphp
@if ($flagKind !== null)
    <span
        class="lml-ra-yearly-flag lml-ra-yearly-flag--{{ $flagKind === 'done' ? 'done' : 'due' }}"
        data-ra-yearly-flag="{{ $flagKind }}"
    >
        @if ($flagKind === 'done')
            Assessed this year{{ $flagDate !== '' ? ' ('.$flagDate.')' : '' }}
        @elseif ($flagKind === 'never')
            Due: never assessed
        @else
            Due: not yet assessed this year
        @endif
    </span>
@endif
