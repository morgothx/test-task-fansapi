@extends('profiles.layout')
@section('title', $profile->username)
@section('content')
<p class="nav"><a href="/profiles">&larr; all profiles</a></p>
<h1>{{ $profile->username }} <span class="muted">({{ $profile->account }})</span></h1>
<table>
<tr><th>likes</th><td class="{{ $profile->likes === 0 ? 'warn' : '' }}">{{ $profile->likes ?? '-' }}</td>
    <th>revision</th><td>{{ $profile->revision ?? '-' }}</td></tr>
<tr><th>last attempt</th><td>{{ $profile->last_attempt_at?->format('Y-m-d H:i:s') ?? '-' }}</td>
    <th>last success</th><td>{{ $profile->last_success_at?->format('Y-m-d H:i:s') ?? '-' }}</td></tr>
<tr><th>last failure</th><td>{{ $profile->last_failure_at?->format('Y-m-d H:i:s') ?? '-' }}</td>
    <th>failure reason</th><td>{{ $profile->last_failure_reason ?? '-' }}</td></tr>
</table>
<h1 style="margin-top:20px">Last {{ $attempts->count() }} attempts</h1>
<table>
<thead><tr><th>started</th><th>handler</th><th>outcome</th><th>http</th><th>failure class</th><th>failure reason</th><th>decision</th><th class="num">delay ms</th></tr></thead>
<tbody>
@forelse ($attempts as $attempt)
<tr class="attempt">
    <td>{{ $attempt->started_at?->format('H:i:s') ?? '-' }}</td>
    <td>{{ class_basename($attempt->handler) }}</td>
    <td class="{{ $attempt->outcome === 'marked_success' ? 'warn' : '' }}">{{ $attempt->outcome }}</td>
    <td>{{ $attempt->http_status ?? '-' }}</td>
    <td>{{ $attempt->failure_class ?? '-' }}</td>
    <td>{{ $attempt->failure_reason ?? '-' }}</td>
    <td>{{ $attempt->decision ?? '-' }}</td>
    <td class="num">{{ $attempt->delay_ms ?? '-' }}</td>
</tr>
@empty
<tr><td colspan="8" class="muted">No attempts recorded.</td></tr>
@endforelse
</tbody>
</table>
@endsection
