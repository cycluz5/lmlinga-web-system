<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Your LMLinga temporary password</title>
</head>
<body>
    <p>Hello {{ $residentName }},</p>
    <p>Thank you for registering with the LMLinga health chatbot. Your temporary password is below.</p>
    <p>Temporary password: <strong>{{ $temporaryPassword }}</strong></p>
    <p>Log in at <a href="{{ $loginUrl }}">{{ $loginUrl }}</a> with this email address and the temporary password.</p>
    <p>
        This temporary password is valid for {{ $expiryHours }} {{ \Illuminate\Support\Str::plural('hour', $expiryHours) }}.
        The first time you sign in you will be asked to choose your own password.
    </p>
    <p>If you did not ask for this, you can ignore this email. The temporary password stops working after it expires.</p>
</body>
</html>
