<div style="font-family: Arial, sans-serif; max-width: 520px; margin: 0 auto; color: #17201a;">
    <h1 style="font-size: 22px;">Verify your TrackTour email</h1>
    <p>Hello {{ $name }},</p>
    <p>Verify your Gmail address to finish creating your TrackTour tourist account.</p>
    <p>
        <a href="{{ $verificationUrl }}" style="display: inline-block; padding: 12px 20px; background: #0b5d2e; color: #fff; text-decoration: none; border-radius: 6px;">
            Verify email address
        </a>
    </p>
    <p>This link expires in {{ $expiresInMinutes }} minutes. If you did not create this account, you can ignore this message.</p>
    <p>If the button does not work, copy and paste this link into your browser:</p>
    <p><a href="{{ $verificationUrl }}">{{ $verificationUrl }}</a></p>
</div>
