{{-- Plain-text twin of invitation.blade.php --}}
@php $lang = $locale ?? app()->getLocale(); @endphp
{{ __('emails.invitation.heading', ['clinic' => $clinic], $lang) }}

{{ __('emails.invitation.greeting', ['name' => $user->name], $lang) }}

{{ __('emails.invitation.intro', ['clinic' => $clinic, 'role' => $role], $lang) }}

{{ $url }}

{{ __('emails.invitation.expire', ['count' => $expireMinutes], $lang) }}

{{ __('emails.invitation.ignore', [], $lang) }}

{{ __('emails.invitation.closing', [], $lang) }}

--
{{ config('app.name') }} · {{ __('emails.footer_tagline', [], $lang) }}
