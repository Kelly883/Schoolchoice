<!DOCTYPE html>
<html lang="en">
<body style="font-family: Arial, Helvetica, sans-serif; color: #1f2937; line-height: 1.6;">
  <p style="white-space: pre-line;">{{ $bodyText }}</p>
  @if ($actionUrl !== '')
    <p><a href="{{ $actionUrl }}" style="color: #1d4ed8;">View in the school portal</a></p>
  @endif
  <p style="color: #6b7280; font-size: 13px;">— {{ $schoolName }}</p>
  <p style="color: #6b7280; font-size: 13px;">You can change which of these emails you receive in your portal notification settings.</p>
</body>
</html>
