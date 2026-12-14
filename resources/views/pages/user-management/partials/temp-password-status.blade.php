@php
    $tempState = (string) ($worker['temp_password_state'] ?? 'none');
    $tempExpires = trim((string) ($worker['temp_password_expires_at'] ?? ''));
@endphp
<p class="lml-hw-create__generate-hint mb-0" data-hw-temp-password-status="{{ $tempState }}">
    @if ($tempState === 'pending')
        Temporary password pending{{ $tempExpires !== '' ? ' until '.$tempExpires : '' }}. The worker has not set a new password yet.
    @elseif ($tempState === 'expired')
        Temporary password expired{{ $tempExpires !== '' ? ' on '.$tempExpires : '' }}. Send a new temporary password so the worker can sign in.
    @else
        No temporary password pending.
    @endif
</p>
