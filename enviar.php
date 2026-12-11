<?php
// Córdoba Soluciona · receptor del formulario de contacto (Hostinger, PHP 8).
// Guarda el lead en leads.log, avisa al grupo de Telegram y redirige a /gracias/. Sin dependencias.

declare(strict_types=1);

// 13-oct-2026: el buzón info@ deja de pagarse (caduca el 20-oct). El lead ya no se manda por correo:
// queda en leads.log y llega al grupo de Telegram. El formulario abre además WhatsApp con los datos.

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: /contacto/', true, 303);
    exit;
}

// Honeypot: el campo "empresa" está oculto; si viene relleno, es un bot.
if (!empty($_POST['empresa'] ?? '')) {
    header('Location: /gracias/', true, 303);
    exit;
}

$limpiar = static fn(string $k, int $max = 500): string => mb_substr(trim(strip_tags((string) ($_POST[$k] ?? ''))), 0, $max);

$nombre = $limpiar('nombre', 120);
$telefono = $limpiar('telefono', 30);
$email = filter_var($limpiar('email', 120), FILTER_VALIDATE_EMAIL) ?: '';
$localidad = $limpiar('localidad', 120);
$reforma = $limpiar('reforma', 60);
$mensaje = $limpiar('mensaje', 3000);
$origen = $limpiar('origen', 200);
$privacidad = isset($_POST['privacidad']);
// Canal que eligió en el formulario: 'whatsapp' (se abre su chat con los datos) o 'correo' (envío clásico).
$canal = ($_POST['canal'] ?? '') === 'whatsapp' ? 'whatsapp' : 'correo';

if ($nombre === '' || $telefono === '' || $localidad === '' || $reforma === '' || !$privacidad) {
    header('Location: /contacto/?error=campos', true, 303);
    exit;
}

// Rate limit muy simple por IP (1 envío cada 30 s) usando un fichero temporal.
$ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
$lock = sys_get_temp_dir() . '/cs_lead_' . md5($ip);
if (is_file($lock) && (time() - (int) filemtime($lock)) < 30) {
    header('Location: /gracias/', true, 303);
    exit;
}
touch($lock);


// Registro local del lead, fuera de public_html (no accesible por web).
// Guarda fecha e IP como prueba del consentimiento (RGPD, art. 7.1).
$log = __DIR__ . '/../leads.log';
$consentimiento = ['fecha' => date('c'), 'ip' => $ip, 'privacidad' => true];
@file_put_contents($log, date('c') . "\t" . json_encode(compact('nombre', 'telefono', 'email', 'localidad', 'reforma', 'origen', 'canal', 'mensaje', 'consentimiento'), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n", FILE_APPEND | LOCK_EX);

// Aviso inmediato al grupo de Telegram de la red, en el tema del oficio.
// Config privada fuera de public_html (token, chat y temas); si falta o Telegram falla, el correo y el log ya están hechos.
$config = @include __DIR__ . '/../cordobasoluciona-telegram.php';
if (is_array($config) && !empty($config['telegram_token']) && function_exists('curl_init')) {
    // slug de data/services.ts => [emoji, oficio, régimen, etiqueta]
    $oficios = [
        'reforma-bano' => ['🛁', 'BAÑO', 'obra', 'bano'],
        'reforma-cocina' => ['🍳', 'COCINA', 'obra', 'cocina'],
        'suelos-laminados' => ['🟫', 'SUELOS', 'montaje', 'suelos'],
        'puertas-y-armarios' => ['🪵', 'PUERTAS Y ARMARIOS', 'montaje', 'puertas'],
        'pintura' => ['🎨', 'PINTURA', 'montaje', 'pintura'],
        'alicatado' => ['🧱', 'ALICATADO', 'obra', 'alicatado'],
        'reforma-integral' => ['🏠', 'REFORMA INTEGRAL', 'obra', 'integral'],
    ];
    [$emoji, $oficio, $regimen, $etiqueta] = $oficios[$reforma] ?? ['❓', mb_strtoupper($reforma), '', 'otros'];
    $visita = match (true) {
        $reforma === 'reforma-integral' => ' (visita de medición hasta 200 €)',
        $regimen === 'obra' => ' (visita de medición 50–150 €)',
        $regimen === 'montaje' => ' (sin visita previa)',
        default => '',
    };
    $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

    $texto = implode("\n", array_filter([
        $emoji . ' <b>' . $h($oficio) . ($regimen !== '' ? ' · ' . mb_strtoupper($regimen) : '') . '</b>' . $visita,
        '<b>' . $h($nombre) . '</b> · ' . $h($localidad),
        '📱 ' . $h($telefono) . ($email !== '' ? ' · ✉️ ' . $h($email) : ''),
        '📍 llegó por: Córdoba Soluciona → ' . $h($origen),
        '🕐 ' . date('d-m H:i'),
        $canal === 'whatsapp' ? '📲 <b>Eligió WhatsApp</b>: se le abrió el chat con estos datos, mira si ya ha escrito' : '✉️ Envió el formulario: escríbele tú',
        $mensaje !== '' ? '💬 «' . $h(mb_substr($mensaje, 0, 600)) . '»' : null,
        '',
        "#{$etiqueta} #cordobasoluciona" . ($regimen !== '' ? " #{$regimen}" : ''),
    ], static fn($l) => $l !== null));

    // wa.me exige el número con prefijo de país y solo dígitos.
    $digitos = preg_replace('/\D+/', '', $telefono);
    if (strlen($digitos) === 9) {
        $digitos = '34' . $digitos;
    }
    $saludo = "Hola {$nombre}, soy de Córdoba Soluciona. Te escribo por la reforma que nos pediste en la web.";

    $aviso = [
        'chat_id' => $config['telegram_chat_id'],
        'text' => $texto,
        'parse_mode' => 'HTML',
        'disable_web_page_preview' => true,
        'reply_markup' => ['inline_keyboard' => [[['text' => '💬 Contestar por WhatsApp', 'url' => "https://wa.me/{$digitos}?text=" . rawurlencode($saludo)]]]],
    ];
    $tema = $config['telegram_temas'][$reforma] ?? $config['telegram_temas']['otros'] ?? null;
    if ($tema !== null) {
        $aviso['message_thread_id'] = $tema;
    }

    $ch = curl_init("https://api.telegram.org/bot{$config['telegram_token']}/sendMessage");
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($aviso, JSON_UNESCAPED_UNICODE),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_TIMEOUT => 5,
    ]);
    $respuesta = curl_exec($ch);
    if ($respuesta === false || !(json_decode((string) $respuesta, true)['ok'] ?? false)) {
        // Sin el token en el log: solo el motivo.
        @file_put_contents(__DIR__ . '/../telegram-errores.log', date('c') . "\t" . (curl_error($ch) ?: mb_substr((string) $respuesta, 0, 300)) . "\n", FILE_APPEND | LOCK_EX);
    }
    curl_close($ch);
}

header('Location: /gracias/', true, 303);
exit;
