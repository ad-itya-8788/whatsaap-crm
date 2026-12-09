<x-mail::message>
# Welcome, {{ $memberName }}

A team administrator created your Aayojan AI Ping account. Choose your own password to sign in.

<x-mail::button :url="$setupUrl">
Set your password
</x-mail::button>

The link expires after {{ config('auth.passwords.'.config('auth.defaults.passwords').'.expire') }} minutes. If the link expires, you can request a new one using **Forgot password** on the sign-in page.

If you were not expecting this email, you can ignore it.
</x-mail::message>
