<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ config('app.name') }}</title>
</head>
<body style="margin:0;padding:0;background-color:#f4f2fb;color:#27272a;">
<table class="wrapper" width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr><td align="center">
<table class="content" width="100%" cellpadding="0" cellspacing="0" role="presentation">
{!! $header ?? '' !!}
<tr><td class="body" width="100%" align="center" style="padding:0 12px">
<!--[if mso]><table role="presentation" width="600" align="center"><tr><td><![endif]-->
<table class="inner-body" align="center" width="100%" cellpadding="0" cellspacing="0" role="presentation" style="width:100%;max-width:600px;margin:0 auto;background-color:#ffffff;border:1px solid #e4dff0;border-top:4px solid {{ \App\Support\MailBrand::color() }};border-radius:12px;">
<tr><td class="content-cell" style="padding:24px;overflow-wrap:break-word;word-break:normal;">
{!! Illuminate\Mail\Markdown::parse($slot) !!}
{!! $subcopy ?? '' !!}
</td></tr>
</table>
<!--[if mso]></td></tr></table><![endif]-->
</td></tr>
{!! $footer ?? '' !!}
</table>
</td></tr>
</table>
</body>
</html>
