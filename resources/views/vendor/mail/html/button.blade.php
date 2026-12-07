@props(['url', 'color' => 'primary', 'align' => 'center'])
@php
    $bg = match ($color) { 'error', 'red' => '#b91c1c', 'success', 'green' => '#047857', default => \App\Support\MailBrand::color() };
    $rgb = array_map(fn ($offset) => hexdec(substr($bg, $offset, 2)) / 255, [1, 3, 5]);
    $linear = array_map(fn ($v) => $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $rgb);
    $luminance = $linear[0] * 0.2126 + $linear[1] * 0.7152 + $linear[2] * 0.0722;
    if (1.05 / ($luminance + 0.05) < 4.5) $bg = '#6d28d9';
@endphp
<table class="action" align="{{ $align }}" width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td align="{{ $align }}">
<table width="100%" border="0" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td align="{{ $align }}">
<table border="0" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td>
<a href="{{ $url }}" class="button" target="_blank" rel="noopener" style="color:#ffffff;font-weight:700;line-height:20px;text-decoration:none;background-color:{{ $bg }};border-color:{{ $bg }};border-top:12px solid {{ $bg }};border-bottom:12px solid {{ $bg }};border-left:22px solid {{ $bg }};border-right:22px solid {{ $bg }};">{!! $slot !!}</a>
</td>
</tr>
</table>
</td>
</tr>
</table>
</td>
</tr>
</table>
