<x-mail::message>
# Test email

This is a test email from The Real CRM. It was sent from System status to the person who clicked Send test email.

Thanks,<br>
{{ config('app.company_name') ?: config('app.name') }}
</x-mail::message>
