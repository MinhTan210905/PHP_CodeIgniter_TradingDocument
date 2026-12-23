<!DOCTYPE html>
<html lang="vi">
<head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body style="margin:0;padding:0;background:#f0f4f8;font-family:Inter,Arial,sans-serif;">
    <table width="100%" cellpadding="0" cellspacing="0" style="padding:40px 20px;">
        <tr><td align="center">
            <table width="560" cellpadding="0" cellspacing="0" style="background:#ffffff;border-radius:16px;overflow:hidden;box-shadow:0 4px 24px rgba(0,0,0,0.08);max-width:560px;width:100%;">
                <tr>
                    <td style="background:linear-gradient(135deg,#003F8A,#0052B4);padding:32px 40px;text-align:center;">
                        <h1 style="margin:0;color:#ffffff;font-size:22px;font-weight:800;letter-spacing:-0.5px;">HCMUE BookSwap</h1>
                        <p style="margin:6px 0 0;color:rgba(255,255,255,0.75);font-size:13px;">Đại học Sư phạm TP.HCM</p>
                    </td>
                </tr>
                <tr>
                    <td style="padding:40px 40px 32px;">
                        <p style="margin:0 0 16px;font-size:16px;color:#374151;">Xin chào <strong><?= htmlspecialchars($full_name, ENT_QUOTES, 'UTF-8') ?></strong>,</p>
                        <p style="margin:0 0 24px;font-size:14px;color:#6B7280;line-height:1.7;"><?= htmlspecialchars($intro, ENT_QUOTES, 'UTF-8') ?></p>
                        <div style="background:#F0F5FF;border:2px dashed #003F8A;border-radius:12px;padding:28px;text-align:center;margin:0 0 28px;">
                            <p style="margin:0 0 8px;font-size:12px;color:#6B7280;letter-spacing:1px;text-transform:uppercase;">Mã xác thực của bạn</p>
                            <span style="font-size:42px;font-weight:800;color:#003F8A;letter-spacing:10px;"><?= htmlspecialchars($otp, ENT_QUOTES, 'UTF-8') ?></span>
                            <p style="margin:12px 0 0;font-size:12px;color:#9CA3AF;">⏱ Có hiệu lực trong <strong>5 phút</strong></p>
                        </div>
                        <p style="margin:0 0 8px;font-size:13px;color:#9CA3AF;">Không đưa mã này cho bất kỳ ai, kể cả người tự xưng là quản trị viên. Nếu bạn không yêu cầu, vui lòng bỏ qua email này.</p>
                    </td>
                </tr>
                <tr>
                    <td style="background:#F8FAFC;padding:20px 40px;border-top:1px solid #E5E7EB;text-align:center;">
                        <p style="margin:0;font-size:12px;color:#9CA3AF;">&copy; <?= date('Y') ?> HCMUE BookSwap &mdash; Đại học Sư phạm TP.HCM</p>
                    </td>
                </tr>
            </table>
        </td></tr>
    </table>
</body>
</html>
