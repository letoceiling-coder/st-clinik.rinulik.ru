<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>{{ $subjectLine }}</title>
</head>
<body style="margin:0;padding:0;background:#f5f4f0;">
    @if ($preheader)
        <div style="display:none;max-height:0;overflow:hidden;opacity:0;font-size:1px;line-height:1px;color:#f5f4f0;">{{ $preheader }}</div>
    @endif
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f5f4f0;padding:24px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;">
                    <tr>
                        <td style="padding:0 8px 16px;">
                            <table role="presentation" cellpadding="0" cellspacing="0">
                                <tr>
                                    <td style="vertical-align:middle;padding-right:10px;"><img src="{{ $logoUrl }}" width="36" height="36" alt="" style="display:block;border:0;border-radius:10px;"></td>
                                    <td style="vertical-align:middle;font-family:Arial,Helvetica,sans-serif;font-size:20px;line-height:24px;font-weight:700;color:#151613;">МирКлиник</td>
                                    <td style="vertical-align:middle;padding-left:12px;"><span style="display:inline-block;padding:5px 12px;border-radius:999px;background:#f0f7de;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:16px;font-weight:700;color:#151613;">Каталог стоматологий</span></td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td bgcolor="#ffffff" style="background:#ffffff;border-radius:24px;padding:36px 32px 22px;">
                            {!! $styledBody !!}
                        </td>
                    </tr>
                    @if ($offerUrl)
                    <tr>
                        <td style="padding-top:16px;">
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#171816" style="background:#171816;border-radius:24px;">
                                <tr>
                                    <td style="padding:28px 32px 8px;font-family:Arial,Helvetica,sans-serif;font-size:19px;line-height:26px;font-weight:700;color:#f5f4f0;">Как это работает — за минуту</td>
                                </tr>
                                <tr>
                                    <td style="padding:8px 32px 0;font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:22px;color:#c9cac4;">Короткое видео: как пациенты находят клинику, записываются онлайн и как к вам приходят заявки.</td>
                                </tr>
                                <tr>
                                    <td style="padding:16px 32px 0;">
                                        <a href="{{ $offerUrl }}" style="display:block;text-decoration:none;"><img src="{{ $posterUrl }}" width="536" alt="Смотреть видео" style="display:block;width:100%;max-width:536px;height:auto;border:0;border-radius:16px;"></a>
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding:4px 32px 12px;">
                                        {!! \App\Mail\OfferMail::button($offerUrl, '▶&nbsp;Смотреть видео') !!}
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    @endif
                    <tr>
                        <td style="padding:20px 8px 0;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:19px;color:#5f615a;">
                            Вы получили это письмо как представитель клиники: контакты взяты из открытых источников.
                            <a href="{{ $unsubscribeUrl }}" style="color:#5f615a;">Отписаться от писем</a>.
                            @if ($stopUrl)
                                <a href="{{ $stopUrl }}" style="color:#5f615a;">Убрать страницу клиники из каталога</a>.
                            @endif
                        </td>
                    </tr>
                </table>
                @if ($pixelUrl)
                    <img src="{{ $pixelUrl }}" width="1" height="1" alt="" style="display:block;border:0;">
                @endif
            </td>
        </tr>
    </table>
</body>
</html>
