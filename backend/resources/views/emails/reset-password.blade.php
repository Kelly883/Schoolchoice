<p>Hello {{ $name }},</p>

<p>We received a request to reset your {{ config('app.name') }} password. Open the link below to choose a new password:</p>

<p><a href="{{ $resetUrl }}">{{ $resetUrl }}</a></p>

<p>This link expires in 60 minutes and can be used once. If you did not request a password reset, you can ignore this email; your password will not change.</p>
