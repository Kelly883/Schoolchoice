<p>Hello {{ $name }},</p>

<p>Welcome to {{ config('app.name') }}. Please confirm your email address by opening the link below:</p>

<p><a href="{{ $verificationUrl }}">{{ $verificationUrl }}</a></p>

<p>This link expires in 24 hours and can be used once. If you did not create an account, you can ignore this email.</p>
