<?php

define('BOT_TOKEN', '8830653914:AAEsn_OY2rwOrdLds7knr8OM1saXTUz4eFU');
define('API_URL', 'https://api.telegram.org/bot' . BOT_TOKEN . '/');
define('FORCE_JOIN_CHANNEL', '@YUGBOTS');
define('ADMIN_USERNAME', '@YUGOWNER');
define('BOT_USERNAME', 'YugXOsintBot');

// ─── DATABASE ────────────────────────────────────────────────────────────────

$pdo = new PDO('mysql:host=localhost;dbname=telegram_bot', 'db_user', 'db_pass');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$pdo->exec("
    CREATE TABLE IF NOT EXISTS users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        telegram_id BIGINT UNIQUE NOT NULL,
        username VARCHAR(255) DEFAULT '',
        full_name VARCHAR(255) DEFAULT '',
        free_lookups INT DEFAULT 3,
        premium_balance INT DEFAULT 0,
        referral_code VARCHAR(20) UNIQUE,
        referred_by BIGINT DEFAULT NULL,
        state VARCHAR(50) DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    );
    CREATE TABLE IF NOT EXISTS lookups (
        id INT AUTO_INCREMENT PRIMARY KEY,
        telegram_id BIGINT NOT NULL,
        phone_number VARCHAR(20),
        result TEXT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    );
");

// ─── GET UPDATE ──────────────────────────────────────────────────────────────

$update = json_decode(file_get_contents('php://input'), true);
if (!$update) exit;

$message       = $update['message'] ?? $update['callback_query']['message'] ?? null;
$callbackQuery = $update['callback_query'] ?? null;
$chatId        = $message['chat']['id'] ?? null;
$text          = $message['text'] ?? null;
$firstName     = $message['from']['first_name'] ?? 'User';
$username      = $message['from']['username'] ?? '';
$telegramId    = $message['from']['id'] ?? $callbackQuery['from']['id'] ?? null;
$callbackData  = $callbackQuery['data'] ?? null;

if (!$chatId || !$telegramId) exit;

// ─── HELPERS ─────────────────────────────────────────────────────────────────

function apiRequest($method, $params) {
    $url     = API_URL . $method;
    $context = stream_context_create([
        'http' => [
            'method'  => 'POST',
            'header'  => 'Content-Type: application/json',
            'content' => json_encode($params),
            'timeout' => 15,
        ]
    ]);
    $res = @file_get_contents($url, false, $context);
    return json_decode($res, true);
}

function sendMessage($chatId, $text, $keyboard = null) {
    $params = [
        'chat_id'    => $chatId,
        'text'       => $text,
        'parse_mode' => 'HTML',
    ];
    if ($keyboard) $params['reply_markup'] = $keyboard;
    return apiRequest('sendMessage', $params);
}

function deleteMessage($chatId, $messageId) {
    apiRequest('deleteMessage', [
        'chat_id'    => $chatId,
        'message_id' => $messageId,
    ]);
}

function answerCallback($id, $text = '', $alert = false) {
    apiRequest('answerCallbackQuery', [
        'callback_query_id' => $id,
        'text'              => $text,
        'show_alert'        => $alert,
    ]);
}

function inlineKeyboard($buttons) {
    return ['inline_keyboard' => $buttons];
}

function getOrCreateUser($pdo, $telegramId, $username, $firstName) {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE telegram_id = ?");
    $stmt->execute([$telegramId]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        $code = strtoupper(substr(md5($telegramId . time()), 0, 8));
        $pdo->prepare("INSERT INTO users (telegram_id, username, full_name, referral_code) VALUES (?,?,?,?)")
            ->execute([$telegramId, $username, $firstName, $code]);
        $stmt->execute([$telegramId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    return $user;
}

function getUserState($pdo, $telegramId) {
    $stmt = $pdo->prepare("SELECT state FROM users WHERE telegram_id = ?");
    $stmt->execute([$telegramId]);
    return $stmt->fetchColumn();
}

function setUserState($pdo, $telegramId, $state) {
    $pdo->prepare("UPDATE users SET state = ? WHERE telegram_id = ?")->execute([$state, $telegramId]);
}

function refreshUser($pdo, $telegramId) {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE telegram_id = ?");
    $stmt->execute([$telegramId]);
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

// ─── FORCE JOIN ──────────────────────────────────────────────────────────────

function isJoined($telegramId) {
    $res    = apiRequest('getChatMember', [
        'chat_id' => FORCE_JOIN_CHANNEL,
        'user_id' => $telegramId,
    ]);
    $status = $res['result']['status'] ?? 'left';
    return in_array($status, ['member', 'administrator', 'creator']);
}

function sendForceJoin($chatId) {
    $text = "╔═══════════════════════════╗\n"
          . "║   🔒 ACCESS REQUIRED 🔒  ║\n"
          . "╚═══════════════════════════╝\n\n"
          . "👇 Join our channel to use this bot!\n\n"
          . "1️⃣ Click <b>Join Channel</b>\n"
          . "2️⃣ Click <b>✅ I've Joined</b>\n\n"
          . "🔓 Bot unlocks instantly after joining!";

    sendMessage($chatId, $text, inlineKeyboard([
        [['text' => '📢 Join Channel', 'url' => 'https://t.me/YUGBOTS']],
        [['text' => '✅ I\'ve Joined',  'callback_data' => 'check_join']],
    ]));
}

// ─── LOOKUP API ──────────────────────────────────────────────────────────────

function lookupNumber($phoneNumber) {
    // Primary API
    $url = "https://sbsakib.eu.cc/apis/num_info_v1?key=Demo&num=" . urlencode($phoneNumber);

    $context = stream_context_create([
        'http' => [
            'method'        => 'GET',
            'timeout'       => 15,
            'ignore_errors' => true,
            'header'        => "User-Agent: Mozilla/5.0\r\n",
        ]
    ]);

    $response = @file_get_contents($url, false, $context);

    // Log raw response for debugging
    file_put_contents('/tmp/api_debug.log', date('Y-m-d H:i:s') . " | " . $phoneNumber . " | " . $response . "\n", FILE_APPEND);

    if ($response) {
        $response = trim($response);
        $data     = json_decode($response, true);

        if ($data && json_last_error() === JSON_ERROR_NONE) {

            // SUCCESS response
            if (
                isset($data['status']) &&
                strtolower($data['status']) === 'success' &&
                isset($data['result'])
            ) {
                $r = is_array($data['result']) ? $data['result'] : [];
                return [
                    'valid'    => true,
                    'name'     => $r['name']     ?? 'N/A',
                    'phone'    => $r['phone']    ?? $r['num']      ?? $phoneNumber,
                    'carrier'  => $r['carrier']  ?? $r['operator'] ?? $r['circle'] ?? 'N/A',
                    'location' => $r['location'] ?? $r['state']    ?? 'N/A',
                    'address'  => $r['address']  ?? '',
                    'email'    => $r['email']    ?? '',
                    'alt'      => $r['alt']      ?? '',
                ];
            }

            // ERROR from API
            if (isset($data['status']) && strtolower($data['status']) === 'error') {
                return [
                    'valid' => false,
                    'error' => $data['message'] ?? 'API returned error',
                ];
            }

            // Fallback — fields exist without status
            if (!empty($data['operator']) || !empty($data['carrier']) || !empty($data['name'])) {
                return [
                    'valid'    => true,
                    'name'     => $data['name']     ?? 'N/A',
                    'phone'    => $data['phone']    ?? $phoneNumber,
                    'carrier'  => $data['carrier']  ?? $data['operator'] ?? 'N/A',
                    'location' => $data['location'] ?? $data['state']    ?? 'N/A',
                    'address'  => $data['address']  ?? '',
                    'email'    => $data['email']    ?? '',
                    'alt'      => $data['alt']      ?? '',
                ];
            }
        }

        // Plain text fallback
        if (!empty($response) && !in_array(strtolower($response), ['null','false','error','0','[]','{}'])) {
            return [
                'valid'    => true,
                'name'     => 'N/A',
                'phone'    => $phoneNumber,
                'carrier'  => $response,
                'location' => 'N/A',
                'address'  => '',
                'email'    => '',
                'alt'      => '',
            ];
        }
    }

    // Fallback to cozino API
    $url2     = "https://cozino.site/numapi.php?q=" . urlencode($phoneNumber);
    $response2 = @file_get_contents($url2, false, $context);
    if ($response2) {
        $response2 = trim($response2);
        $data2     = json_decode($response2, true);
        if ($data2 && (!empty($data2['operator']) || !empty($data2['carrier']))) {
            return [
                'valid'    => true,
                'name'     => $data2['name']     ?? 'N/A',
                'phone'    => $phoneNumber,
                'carrier'  => $data2['carrier']  ?? $data2['operator'] ?? 'N/A',
                'location' => $data2['location'] ?? $data2['circle']   ?? 'N/A',
                'address'  => '',
                'email'    => '',
                'alt'      => '',
            ];
        }
        if (!empty($response2) && !in_array(strtolower($response2), ['null','false','error','0'])) {
            return [
                'valid'    => true,
                'name'     => 'N/A',
                'phone'    => $phoneNumber,
                'carrier'  => $response2,
                'location' => 'N/A',
                'address'  => '',
                'email'    => '',
                'alt'      => '',
            ];
        }
    }

    return ['valid' => false];
}

// ─── SCREENS ─────────────────────────────────────────────────────────────────

function sendWelcome($chatId, $user, $firstName) {
    $free    = $user['free_lookups'];
    $premium = $user['premium_balance'];
    $total   = $free + $premium;

    $text = "╔═══════════════════════════╗\n"
          . "║   🌟 WELCOME BACK! 🌟   ║\n"
          . "╚═══════════════════════════╝\n\n"
          . "👋 Hello, <b>" . htmlspecialchars($firstName) . "</b>!\n\n"
          . "━━━━━━━━━━━━━━━━━━━━━\n"
          . "🔒 100% Secure & Private\n"
          . "━━━━━━━━━━━━━━━━━━━━━\n\n"
          . "┏━━━━━━━━━━━━━━━━━━━┓\n"
          . "┃  💰 YOUR BALANCE   ┃\n"
          . "┗━━━━━━━━━━━━━━━━━━━┛\n\n"
          . "🆓 Free Lookups: {$free}/3\n"
          . "💎 Premium Balance: {$premium}\n"
          . "━━━━━━━━━━━━━━━━━━━━━\n"
          . "📊 Total Available: {$total}\n\n"
          . "╚═══════════════════════════╝\n\n"
          . "👇 Choose an option below\n\n"
          . "© 2024 @YUGOWNER. All Rights Reserved.";

    sendMessage($chatId, $text, inlineKeyboard([
        [
            ['text' => '🔍 Start',        'callback_data' => 'start_lookup'],
            ['text' => '💳 Buy Credit',   'callback_data' => 'buy_credit'],
        ],
        [
            ['text' => '💰 My Balance',   'callback_data' => 'my_balance'],
            ['text' => '👥 Refer & Earn', 'callback_data' => 'refer_earn'],
        ],
        [
            ['text' => '👤 My Profile',   'callback_data' => 'my_profile'],
            ['text' => '❓ Help Centre',  'callback_data' => 'help_centre'],
        ],
    ]));
}

function sendLookupScreen($chatId, $total) {
    $text = "╔═══════════════════════════╗\n"
          . "║   🔍 NUMBER LOOKUP     ║\n"
          . "╚═══════════════════════════╝\n\n"
          . "📱 Send a 10-digit mobile number\n\n"
          . "💎 Available Credits: <b>{$total}</b>\n\n"
          . "⚡ Results in seconds!";

    sendMessage($chatId, $text, inlineKeyboard([
        [['text' => '💳 Buy Credit', 'callback_data' => 'buy_credit']],
        [['text' => '🏠 Main Menu',  'callback_data' => 'main_menu']],
    ]));
}

function sendBalanceScreen($chatId, $user) {
    $free    = $user['free_lookups'];
    $premium = $user['premium_balance'];
    $total   = $free + $premium;

    $text = "┏━━━━━━━━━━━━━━━━━━━┓\n"
          . "┃  💰 YOUR BALANCE   ┃\n"
          . "┗━━━━━━━━━━━━━━━━━━━┛\n\n"
          . "🆓 Free Lookups: <b>{$free}</b>/3\n"
          . "💎 Premium Balance: <b>{$premium}</b>\n"
          . "━━━━━━━━━━━━━━━━━━━━━\n"
          . "📊 Total Available: <b>{$total}</b>";

    sendMessage($chatId, $text, inlineKeyboard([
        [['text' => '💳 Buy More Credits', 'callback_data' => 'buy_credit']],
        [['text' => '🏠 Main Menu',        'callback_data' => 'main_menu']],
    ]));
}

function sendReferScreen($chatId, $user) {
    $link = "https://t.me/YugXOsintBot?start=ref_{$user['referral_code']}";
    $text = "👥 <b>Refer & Earn</b>\n\n"
          . "━━━━━━━━━━━━━━━━━━━━━\n"
          . "🔗 Your Referral Link:\n"
          . "<code>{$link}</code>\n\n"
          . "━━━━━━━━━━━━━━━━━━━━━\n"
          . "🎁 Earn <b>1 free lookup</b> per referral!\n"
          . "📤 Share your link & grow your balance!";

    sendMessage($chatId, $text, inlineKeyboard([
        [['text' => '📤 Share Link', 'url' => "https://t.me/share/url?url={$link}&text=Join+@YugXOsintBot!"]],
        [['text' => '🏠 Main Menu',  'callback_data' => 'main_menu']],
    ]));
}

function sendProfileScreen($chatId, $user, $firstName, $username, $telegramId) {
    $text = "┏━━━━━━━━━━━━━━━━━━━┓\n"
          . "┃    👤 MY PROFILE   ┃\n"
          . "┗━━━━━━━━━━━━━━━━━━━┛\n\n"
          . "🆔 ID       : <code>{$telegramId}</code>\n"
          . "👋 Name     : <b>" . htmlspecialchars($firstName) . "</b>\n"
          . "📛 Username : @" . htmlspecialchars($username) . "\n\n"
          . "━━━━━━━━━━━━━━━━━━━━━\n"
          . "🆓 Free Lookups : <b>{$user['free_lookups']}</b>\n"
          . "💎 Premium      : <b>{$user['premium_balance']}</b>\n"
          . "📊 Total        : <b>" . ($user['free_lookups'] + $user['premium_balance']) . "</b>\n\n"
          . "━━━━━━━━━━━━━━━━━━━━━\n"
          . "🔑 Ref Code : <code>{$user['referral_code']}</code>\n"
          . "📅 Joined   : " . date('d M Y', strtotime($user['created_at']));

    sendMessage($chatId, $text, inlineKeyboard([
        [['text' => '🏠 Main Menu', 'callback_data' => 'main_menu']],
    ]));
}

function sendBuyScreen($chatId) {
    $text = "💳 <b>Buy Credits</b>\n\n"
          . "━━━━━━━━━━━━━━━━━━━━━\n"
          . "🔹 10 Lookups  — ₹50\n"
          . "🔹 25 Lookups  — ₹100\n"
          . "🔹 50 Lookups  — ₹180\n"
          . "🔹 100 Lookups — ₹300\n"
          . "━━━━━━━━━━━━━━━━━━━━━\n\n"
          . "📩 Contact admin to purchase:\n"
          . "@YUGOWNER";

    sendMessage($chatId, $text, inlineKeyboard([
        [['text' => '👨‍💼 Contact Admin', 'url' => 'https://t.me/YUGOWNER']],
        [['text' => '🏠 Main Menu',      'callback_data' => 'main_menu']],
    ]));
}

function sendHelpScreen($chatId) {
    $text = "❓ <b>Help Centre</b>\n\n"
          . "━━━━━━━━━━━━━━━━━━━━━\n"
          . "📌 <b>How to use:</b>\n"
          . "1️⃣ Click <b>Start</b>\n"
          . "2️⃣ Enter a 10-digit number\n"
          . "3️⃣ Get instant lookup result\n\n"
          . "━━━━━━━━━━━━━━━━━━━━━\n"
          . "💡 <b>Credits Info:</b>\n"
          . "🆓 New users get 3 free lookups\n"
          . "💎 Buy more credits anytime\n"
          . "👥 Refer friends to earn free lookups\n\n"
          . "━━━━━━━━━━━━━━━━━━━━━\n"
          . "🔒 All searches are 100% private\n\n"
          . "📞 Support: @YUGOWNER";

    sendMessage($chatId, $text, inlineKeyboard([
        [['text' => '📞 Contact Support', 'url' => 'https://t.me/YUGOWNER']],
        [['text' => '🏠 Main Menu',       'callback_data' => 'main_menu']],
    ]));
}

// ─── INIT ────────────────────────────────────────────────────────────────────

$user = getOrCreateUser($pdo, $telegramId, $username, $firstName);

// ─── CALLBACK HANDLER ────────────────────────────────────────────────────────

if ($callbackQuery) {
    answerCallback($callbackQuery['id']);

    if ($callbackData === 'check_join') {
        if (isJoined($telegramId)) {
            $user = refreshUser($pdo, $telegramId);
            sendWelcome($chatId, $user, $firstName);
        } else {
            answerCallback($callbackQuery['id'], '❌ You have not joined yet!', true);
            sendForceJoin($chatId);
        }
        exit;
    }

    if (!isJoined($telegramId)) {
        sendForceJoin($chatId);
        exit;
    }

    $user = refreshUser($pdo, $telegramId);

    switch ($callbackData) {
        case 'start_lookup':
            $total = $user['free_lookups'] + $user['premium_balance'];
            if ($total <= 0) {
                sendMessage($chatId, "❌ <b>No Credits!</b>\n\nYou have no lookups left.\nBuy credits to continue.", inlineKeyboard([
                    [['text' => '💳 Buy Credit', 'callback_data' => 'buy_credit']],
                    [['text' => '🏠 Main Menu',  'callback_data' => 'main_menu']],
                ]));
            } else {
                setUserState($pdo, $telegramId, 'awaiting_number');
                sendLookupScreen($chatId, $total);
            }
            break;
        case 'my_balance':  sendBalanceScreen($chatId, $user); break;
        case 'refer_earn':  sendReferScreen($chatId, $user); break;
        case 'my_profile':  sendProfileScreen($chatId, $user, $firstName, $username, $telegramId); break;
        case 'buy_credit':  sendBuyScreen($chatId); break;
        case 'help_centre': sendHelpScreen($chatId); break;
        case 'main_menu':
            setUserState($pdo, $telegramId, null);
            $user = refreshUser($pdo, $telegramId);
            sendWelcome($chatId, $user, $firstName);
            break;
    }
    exit;
}

// ─── TEXT HANDLER ────────────────────────────────────────────────────────────

if ($text) {

    if (strpos($text, '/start') === 0) {
        $parts = explode(' ', $text);
        if (isset($parts[1]) && strpos($parts[1], 'ref_') === 0) {
            $refCode = str_replace('ref_', '', $parts[1]);
            if ($refCode !== $user['referral_code'] && !$user['referred_by']) {
                $stmt = $pdo->prepare("SELECT * FROM users WHERE referral_code = ?");
                $stmt->execute([$refCode]);
                $referrer = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($referrer) {
                    $pdo->prepare("UPDATE users SET free_lookups = free_lookups + 1 WHERE telegram_id = ?")->execute([$referrer['telegram_id']]);
                    $pdo->prepare("UPDATE users SET referred_by = ? WHERE telegram_id = ?")->execute([$referrer['telegram_id'], $telegramId]);
                    sendMessage($referrer['telegram_id'], "🎉 <b>New Referral!</b>\n\nSomeone joined using your link!\n✅ +1 free lookup added!");
                }
            }
        }
        if (!isJoined($telegramId)) {
            sendForceJoin($chatId);
        } else {
            sendWelcome($chatId, $user, $firstName);
        }
        exit;
    }

    if (!isJoined($telegramId)) {
        sendForceJoin($chatId);
        exit;
    }

    $user  = refreshUser($pdo, $telegramId);
    $state = getUserState($pdo, $telegramId);

    if ($state === 'awaiting_number') {
        $number = preg_replace('/\D/', '', $text);

        if (strlen($number) !== 10) {
            sendMessage($chatId, "❌ <b>Invalid Number!</b>\n\nPlease send a valid <b>10-digit</b> mobile number.\n\nExample: <code>9876543210</code>", inlineKeyboard([
                [['text' => '🏠 Main Menu', 'callback_data' => 'main_menu']],
            ]));
            exit;
        }

        $total = $user['free_lookups'] + $user['premium_balance'];
        if ($total <= 0) {
            setUserState($pdo, $telegramId, null);
            sendMessage($chatId, "❌ No credits left!", inlineKeyboard([
                [['text' => '💳 Buy Credit', 'callback_data' => 'buy_credit']],
                [['text' => '🏠 Main Menu',  'callback_data' => 'main_menu']],
            ]));
            exit;
        }

