<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
@if (($refresh ?? 0) > 0)
<meta http-equiv="refresh" content="{{ $refresh }}">
@endif
<title>@yield('title') - profile refresh</title>
<style>
body{font:14px/1.4 system-ui,sans-serif;margin:24px;color:#1b1f23}
h1{font-size:20px;margin:0 0 12px}
table{border-collapse:collapse;width:100%}
th,td{text-align:left;padding:5px 10px;border-bottom:1px solid #e1e4e8;white-space:nowrap}
th{background:#f6f8fa}
.num{text-align:right;font-variant-numeric:tabular-nums}
.warn{background:#ffeef0;color:#86181d;font-weight:600}
.muted{color:#6a737d}
form,.nav{margin:0 0 12px}
input[type=search]{padding:4px 8px;width:260px}
a{color:#0366d6}
</style>
</head>
<body>
@yield('content')
</body>
</html>
