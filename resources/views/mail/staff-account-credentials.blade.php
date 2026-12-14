<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>LMLinga Health Worker Account</title>
</head>
<body>
    <p>Hello {{ $workerName }},</p>
    @if ($isReset)
        <p>An administrator sent a new temporary password for your LMLinga health worker account. Your previous password no longer works.</p>
    @else
        <p>An LMLinga health worker account was created for this email address. Your temporary login details are below.</p>
    @endif
    <p>
        Username: <strong>{{ $loginIdentity }}</strong><br>
        Email: <strong>{{ $loginEmail }}</strong><br>
        Temporary password: <strong>{{ $temporaryPassword }}</strong>
    </p>
    <p>Log in at <a href="{{ $loginUrl }}">{{ $loginUrl }}</a>.</p>
    <p>
        This temporary password is valid for {{ $expiryHours }} {{ \Illuminate\Support\Str::plural('hour', $expiryHours) }}.
        When you log in for the first time you must set a new password before you can use the system.
    </p>
    <p>Do not share this password with anyone, including barangay staff.</p>
    <p>If you were not expecting this email, you may ignore it. The temporary password stops working after it expires.</p>
</body>
</html>
