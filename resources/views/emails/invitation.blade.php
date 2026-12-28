@extends('emails.layout')

@section('content')
@php $lang = $locale ?? app()->getLocale(); @endphp

<h1 style="{!! $s['h1'] !!}">{{ __('emails.invitation.heading', ['clinic' => $clinic], $lang) }}</h1>

<p style="{!! $s['p'] !!}">{{ __('emails.invitation.greeting', ['name' => $user->name], $lang) }}</p>

<p style="{!! $s['p'] !!}">{{ __('emails.invitation.intro', ['clinic' => $clinic, 'role' => $role], $lang) }}</p>

<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
    <tr>
        <td style="{!! $s['btnWrap'] !!}">
            <a href="{{ $url }}" style="{!! $s['btn'] !!}">{{ __('emails.invitation.button', [], $lang) }}</a>
        </td>
    </tr>
</table>

<p style="{!! $s['muted'] !!}">{{ __('emails.invitation.expire', ['count' => $expireMinutes], $lang) }}</p>

<p style="{!! $s['muted'] !!}">{{ __('emails.invitation.fallback', [], $lang) }}</p>
<p style="{!! $s['link'] !!}"><a href="{{ $url }}" style="{!! $s['link'] !!}">{{ $url }}</a></p>

<p style="{!! $s['muted'] !!}">{{ __('emails.invitation.ignore', [], $lang) }}</p>

<p style="{!! $s['p'] !!}">{{ __('emails.invitation.closing', [], $lang) }}</p>
@endsection
