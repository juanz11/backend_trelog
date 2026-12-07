<!DOCTYPE html>
<html>
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Carga masiva confirmada — TR3SLOG</title>
</head>
<body style="margin:0;padding:0;background:#EEF4FC;font-family:Inter,'Noto Sans SC',system-ui,sans-serif;color:#10233F;">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background:#EEF4FC;padding:40px 20px;">
    <tr>
      <td align="center">
        <table role="presentation" width="680" cellspacing="0" cellpadding="0" border="0" style="background:#ffffff;border-radius:18px;overflow:hidden;border:1px solid #DCE6F5;">
          <tr>
            <td style="background:#001B45;padding:32px 40px;text-align:center;">
              <div style="font-family:Montserrat,sans-serif;font-weight:800;font-size:26px;color:#ffffff;letter-spacing:-.02em;">
                TR3<span style="color:#D99A00;">S</span>LOG
              </div>
            </td>
          </tr>
          <tr>
            <td style="padding:40px;">
              <h1 style="font-family:Montserrat,sans-serif;font-weight:800;font-size:24px;color:#001B45;margin:0 0 8px;">Carga masiva confirmada</h1>
              <p style="font-size:16px;line-height:1.7;color:#10233F;margin:0 0 16px;">Hola, {{ $clientName }}</p>
              <p style="font-size:15px;line-height:1.7;color:#10233F;margin:0 0 20px;">
                Recibimos tu carga masiva con <b>{{ $shipments->count() }} envíos</b>@if($import->filename) del archivo <b>{{ $import->filename }}</b>@endif.
                @if($import->failed_count) {{ $import->failed_count }} fila(s) no se pudieron importar. @endif
                Abajo tienes el listado con su número de guía; también va adjunto en un archivo CSV que puedes abrir en Excel.
              </p>

              <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%" style="border-collapse:collapse;font-size:12.5px;border:1px solid #DCE6F5;">
                <tr style="background:#001B45;color:#ffffff;text-align:left;">
                  <th style="padding:8px 10px;">#</th>
                  <th style="padding:8px 10px;">Guía</th>
                  <th style="padding:8px 10px;">Destinatario</th>
                  <th style="padding:8px 10px;">Ciudad</th>
                  <th style="padding:8px 10px;">Ref. cliente</th>
                </tr>
                @foreach($shipments as $i => $s)
                  <tr style="background:{{ $i % 2 ? '#F4F8FD' : '#ffffff' }};">
                    <td style="padding:7px 10px;border-top:1px solid #DCE6F5;color:#6C82A6;">{{ $i + 1 }}</td>
                    <td style="padding:7px 10px;border-top:1px solid #DCE6F5;font-family:Menlo,monospace;"><a href="{{ $s->getTrackingUrl() }}" style="color:#087CF0;text-decoration:none;">{{ $s->tracking_number }}</a></td>
                    <td style="padding:7px 10px;border-top:1px solid #DCE6F5;">{{ $s->recipient_name ?: '—' }}</td>
                    <td style="padding:7px 10px;border-top:1px solid #DCE6F5;">{{ $s->recipient_city ?: $s->destination ?: '—' }}</td>
                    <td style="padding:7px 10px;border-top:1px solid #DCE6F5;color:#6C82A6;">{{ $s->notes ?: '' }}</td>
                  </tr>
                @endforeach
              </table>
            </td>
          </tr>
          <tr>
            <td style="background:#F4F8FD;padding:24px 40px;text-align:center;font-size:12px;color:#6C82A6;border-top:1px solid #DCE6F5;">
              © TR3SLOG — Logistics Solutions
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
