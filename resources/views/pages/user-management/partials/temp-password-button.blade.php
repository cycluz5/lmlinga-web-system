@php
    $tempHours = \App\Support\TemporaryPassword::expiryHours();
@endphp
<form
    method="post"
    action="{{ route('user-management.health-workers.temp-password', ['id' => $worker['id']]) }}"
    data-hw-temp-password-form
    onsubmit="return confirm('Send a new temporary password to this worker? Their current password will stop working. The new password is emailed to them and expires in {{ $tempHours }} {{ \Illuminate\Support\Str::plural('hour', $tempHours) }}.');"
>
    @csrf
    <button type="submit" class="{{ $buttonClass ?? 'lml-hw-wizard__btn lml-hw-wizard__btn--cancel lml-focus-ring' }}" data-hw-send-temp-password>
        Send new temporary password
    </button>
</form>
