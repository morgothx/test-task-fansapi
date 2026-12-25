@extends('profiles.layout')
@section('title', 'Profiles')
@section('content')
<h1>Profiles</h1>
<form method="get" action="/profiles">
    <input type="search" name="q" value="{{ $term }}" maxlength="64" placeholder="username or account">
    @if ($refresh > 0)<input type="hidden" name="refresh" value="{{ $refresh }}">@endif
    <button type="submit">Search</button>
    @if ($term !== '')<a href="/profiles{{ $refresh > 0 ? '?refresh='.$refresh : '' }}">clear</a>@endif
</form>
<p class="nav muted">
    Auto-refresh:
    @foreach ([0 => 'off', 5 => '5 s'] as $seconds => $label)
        @if ($seconds === $refresh)<strong>{{ $label }}</strong>@else<a href="{{ request()->fullUrlWithQuery(['refresh' => $seconds ?: null, 'page' => null]) }}">{{ $label }}</a>@endif
    @endforeach
    · read-only · likes in red are 0
</p>
<table>
<thead><tr><th>account</th><th>username</th><th class="num">likes</th><th class="num">revision</th><th>last attempt</th><th>last success</th><th>last failure</th><th>failure reason</th></tr></thead>
<tbody>
@forelse ($profiles as $profile)
<tr class="profile">
    <td>{{ $profile->account }}</td>
    <td><a href="/profiles/{{ $profile->id }}{{ $refresh > 0 ? '?refresh='.$refresh : '' }}">{{ $profile->username }}</a></td>
    <td class="num {{ $profile->likes === 0 ? 'warn' : '' }}">{{ $profile->likes ?? '-' }}</td>
    <td class="num">{{ $profile->revision ?? '-' }}</td>
    <td>{{ $profile->last_attempt_at?->format('Y-m-d H:i:s') ?? '-' }}</td>
    <td>{{ $profile->last_success_at?->format('Y-m-d H:i:s') ?? '-' }}</td>
    <td>{{ $profile->last_failure_at?->format('Y-m-d H:i:s') ?? '-' }}</td>
    <td>{{ $profile->last_failure_reason ?? '-' }}</td>
</tr>
@empty
<tr><td colspan="8" class="muted">No profiles{{ $term !== '' ? ' match "'.$term.'"' : '' }}.</td></tr>
@endforelse
</tbody>
</table>
<p class="nav">
    @if ($profiles->previousPageUrl())<a href="{{ $profiles->previousPageUrl() }}">previous</a>@endif
    @if ($profiles->nextPageUrl())<a href="{{ $profiles->nextPageUrl() }}">next</a>@endif
</p>
@endsection
