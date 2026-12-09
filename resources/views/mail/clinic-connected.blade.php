<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>Клиника подключена</title>
</head>
<body style="margin:0;padding:0;background:#f5f4f0;">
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
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr>
                        <td bgcolor="#ffffff" style="background:#ffffff;border-radius:24px;padding:36px 32px 28px;font-family:Arial,Helvetica,sans-serif;color:#151613;">
                            <h2 style="margin:0 0 16px;font-size:26px;line-height:32px;font-weight:700;">Клиника подключена</h2>
                            <p style="margin:0 0 20px;font-size:15px;line-height:24px;">«{{ $clinicName }}» теперь управляется из вашего кабинета на МирКлиник. Сохраните это письмо — в нём написано, как входить.</p>

                            <h3 style="margin:0 0 12px;font-size:18px;line-height:26px;font-weight:700;">Как войти в кабинет</h3>
                            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:0 0 8px;">
                                <tr>
                                    <td width="28" valign="top" style="padding:2px 0 12px;"><div style="width:20px;height:20px;border-radius:10px;background:#caf65a;font-size:12px;line-height:20px;font-weight:700;text-align:center;color:#151613;">✓</div></td>
                                    <td valign="top" style="padding:0 0 12px;font-size:15px;line-height:24px;">
                                        @if ($hasPassword)
                                            <strong>По e-mail и паролю:</strong> {{ $email }} и пароль, который вы задали.
                                        @else
                                            <strong>По e-mail:</strong> {{ $email }}. Пароль пока не задан — задайте его в <a href="{{ $profileUrl }}" style="color:#04926f;">профиле</a>.
                                        @endif
                                    </td>
                                </tr>
                                @if ($providerLabels !== [])
                                <tr>
                                    <td width="28" valign="top" style="padding:2px 0 12px;"><div style="width:20px;height:20px;border-radius:10px;background:#caf65a;font-size:12px;line-height:20px;font-weight:700;text-align:center;color:#151613;">✓</div></td>
                                    <td valign="top" style="padding:0 0 12px;font-size:15px;line-height:24px;"><strong>Быстрый вход:</strong> {{ implode(', ', $providerLabels) }} — кнопка на странице входа.</td>
                                </tr>
                                @endif
                            </table>
                            <p style="margin:0 0 14px;font-size:15px;line-height:24px;color:#5f615a;">Привязать соцсеть для быстрого входа можно в кабинете или в профиле.</p>

                            {!! \App\Mail\OfferMail::button($loginUrl, 'Войти в кабинет') !!}

                            <p style="margin:0;font-size:13px;line-height:20px;color:#5f615a;">Забыли пароль — на странице входа есть ссылка для восстановления.</p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:20px 8px 0;font-family:Arial,Helvetica,sans-serif;font-size:12px;line-height:19px;color:#5f615a;">
                            Письмо отправлено, потому что вы подключили клинику на mirklinik.ru. Если это были не вы, ответьте на это письмо.
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
