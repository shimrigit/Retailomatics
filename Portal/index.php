<?php
// The Retailomatics portal: one page with every service (http://localhost/website/Portal/).
// Add a service: a line in $groups. The look follows retailomatics.com (navy, gold, Heebo); its logos are in img/
// (on the site the "black" files are the WHITE ones, for a dark background — img/logo-he-black.png is used here).
date_default_timezone_set('Asia/Jerusalem');

$groups = [
    ['title' => 'חשבוניות וקומקס', 'items' => [
        ['סריקת חשבוניות', 'קריאת חשבוניות ותעודות משלוח, אישור ושכבה מסחרית', '../InvoiceScan/', '🧾'],
        ['BOpack', 'אריזת קבצי היום לקומקס: תעודות, מוצרים חדשים, שינויי מחיר', '../BOpackR/bopack_start.php', '📦'],
        ['טעינה לקומקס (Gateway)', 'הלוח של ה-Gateway: תעודות, מוצרים חדשים, שינויי מחיר, הורדות', 'http://127.0.0.1:3210', '🔌', 'gateway'],
        ['איתור ברקוד בארכיון', 'באילו חשבוניות בארכיון הופיע ברקוד', '../ArchiveSearch/', '🔎'],
    ]],
    ['title' => 'מוצרים ומחירים', 'items' => [
        ['עדכון מוצרים ומחירים', 'מוצרים חדשים מתמונות: ברקוד, שם, מחיר, מחלקה', '../NPharmonized/', '🏷️'],
        ['הורדת תמונות WhatsApp', 'תמונות מוצרים ומחירים מקבוצות הוואטסאפ של הלקוחות', '../WaFetch/', '💬'],
        ['סדרות מוצרים', 'חלוקת המחירון לסדרות, קונפליקטים ותיקוני מחיר', '../Series/', '🗂️'],
        ['שינוי מחיר סדרה', 'ברקוד ← הסדרה ← מחיר חדש ← טעינה לקומקס', '../Series/price_series.php', '✏️'],
    ]],
    ['title' => 'מחירי שוק', 'items' => [
        ['מחירי רשתות (CPD)', 'חיפוש מחיר לפי ברקוד בכל הרשתות', '../Prices/', '🛒'],
        ['השוואת מחירים ממוקדת', 'המוצרים המובילים של החנות מול סניף של רשת', '../PriceCompare/', '⚖️'],
    ]],
    ['title' => 'רכש וכספים', 'items' => [
        ['POAgent', 'הזמנות רכש ותעודות משלוח', '../POAgent/', '🚚'],
        ['POAgent – משתמשים', 'ניהול משתמשים והרשאות ל-POAgent', '../POAgent/users.php', '👥'],
        ['גיול חובות', 'עיבוד Export.xls של חובות פתוחים מקומקס', '../Giyul/', '📅'],
        ['חלוקת חשבוניות', 'בדיקת מהלך הסרק (מעל 5,000), פיצול חשבוניות האמת ללקוחות ובקרה', '../InvoiceSplit/', '🧮'],
        ['רשימת שליחת חשבוניות', 'מי מקבל חשבונית חודשית — מייל או וואטסאפ: הוספה ועריכה', '../InvoiceSplit/recipients.php', '📋'],
    ]],
];
$legacy = [
    ['תהליך החשבוניות הקודם (Harmonized)', '../harmonizedFlow/start_harmonized_flow.php'],
    ['TOE – Tesseract OCR', '../TOE/toe_start.php'],
    ['המלצת הזמנה', '../orderRecommend/orderRecom.php'],
    ['הגדרות ספקים', '../configTools/suppliers_config_setup.php'],
    ['כניסה הישנה (בחירת חנות)', '../index.php'],
];

// Is the Gateway up? (a quick look — the card shows it)
$gwUp = (bool) @fsockopen('127.0.0.1', 3210, $errno, $errstr, 0.3);

$h = fn($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$hour = (int) date('G');
$hello = $hour < 12 ? 'בוקר טוב' : ($hour < 17 ? 'צהריים טובים' : ($hour < 21 ? 'ערב טוב' : 'לילה טוב'));
?>
<!DOCTYPE html>
<html lang="he" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>ריטיילומטיקס – פורטל</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Heebo:wght@300;400;500;700;800&display=swap" rel="stylesheet">
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'%3E%3Crect width='64' height='64' rx='10' fill='%230B1F3A'/%3E%3Cpath d='M18 46V18h14a9 9 0 0 1 0 18H18m14 0 12 10' fill='none' stroke='%23C8922A' stroke-width='6' stroke-linecap='round' stroke-linejoin='round'/%3E%3C/svg%3E">
<style>
    /* the colors and shapes of retailomatics.com (assets/css/main.css) */
    :root { --navy: #0B1F3A; --navy2: #112244; --blue: #1A4FA0; --blue2: #1E5FBE; --gold: #C8922A; --gold2: #E0A93A;
            --light: #F4F6FA; --gray: #6B7A8D; --border: #D8DDE7; --text2: #3D4F62;
            --shadow: 0 4px 28px rgba(11,31,58,.10); --shadow2: 0 12px 48px rgba(11,31,58,.16); --ease: cubic-bezier(.4,0,.2,1); }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: "Heebo", Arial, sans-serif; background: var(--light); color: var(--navy); }
    header { position: relative; overflow: hidden; color: #fff; padding: 30px clamp(16px, 4vw, 64px) 100px;
             background: linear-gradient(160deg, var(--navy) 0%, var(--navy2) 55%, #0D2A52 100%); }
    header::before { content: ""; position: absolute; inset: 0; background-size: 80px 80px;
             background-image: linear-gradient(rgba(255,255,255,.03) 1px, transparent 1px), linear-gradient(90deg, rgba(255,255,255,.03) 1px, transparent 1px); }
    header::after { content: ""; position: absolute; top: 0; right: 0; width: 5px; height: 100%; background: linear-gradient(180deg, var(--gold) 0%, var(--blue2) 100%); }
    .wrap { position: relative; z-index: 1; max-width: 1200px; margin: 0 auto; }
    .top { display: flex; align-items: center; justify-content: space-between; gap: 16px; flex-wrap: wrap; }
    .top img { height: 56px; display: block; }
    .today { font-size: 14px; color: rgba(255,255,255,.7); }
    .eyebrow { display: inline-flex; align-items: center; gap: 10px; margin-top: 46px; font-size: 13px; font-weight: 700; letter-spacing: .12em; color: var(--gold2); }
    .eyebrow::before { content: ""; width: 28px; height: 2px; background: var(--gold); }
    h1 { margin: 12px 0 8px; font-size: clamp(30px, 4vw, 44px); font-weight: 800; line-height: 1.15; }
    h1 em { font-style: normal; color: var(--gold2); }
    .lead { margin: 0; max-width: 640px; font-size: 18px; font-weight: 300; color: rgba(255,255,255,.78); }
    main { max-width: 1200px; margin: -58px auto 0; padding: 0 clamp(16px, 4vw, 64px) 56px; position: relative; z-index: 2; }
    section { background: #fff; border: 1px solid var(--border); border-radius: 4px; box-shadow: var(--shadow); padding: 26px 28px 30px; margin-bottom: 24px; }
    .sec-head { display: flex; align-items: baseline; gap: 12px; margin-bottom: 18px; }
    .sec-head .num { font-size: 13px; font-weight: 700; color: var(--gold); letter-spacing: .12em; }
    .sec-head h2 { margin: 0; font-size: 22px; font-weight: 700; }
    .grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(255px, 1fr)); gap: 16px; }
    a.tile { position: relative; display: flex; gap: 14px; align-items: flex-start; padding: 18px; text-decoration: none; color: inherit;
             background: #fff; border: 1px solid var(--border); border-radius: 4px; transition: transform .28s var(--ease), box-shadow .28s var(--ease), border-color .28s var(--ease); }
    a.tile::before { content: ""; position: absolute; top: -1px; right: -1px; left: -1px; height: 3px; background: var(--gold); transform: scaleX(0); transform-origin: right; transition: transform .28s var(--ease); }
    a.tile:hover { transform: translateY(-3px); box-shadow: var(--shadow2); border-color: transparent; }
    a.tile:hover::before { transform: scaleX(1); }
    .ico { flex: none; width: 46px; height: 46px; display: grid; place-items: center; font-size: 23px; border-radius: 4px; background: var(--light); border: 1px solid var(--border); }
    .tile b { display: block; font-size: 17px; font-weight: 700; margin-bottom: 4px; padding-left: 44px; }
    .tile span { font-size: 14.5px; line-height: 1.5; color: var(--text2); }
    .dot { position: absolute; top: 10px; left: 10px; font-style: normal; font-size: 12px; font-weight: 500; padding: 2px 9px; border-radius: 20px; }
    .dot.on { background: #e5f6ec; color: #1f7a4a; } .dot.off { background: #fbeaea; color: #b3261e; }
    .legacy { display: flex; flex-wrap: wrap; gap: 10px 22px; font-size: 15px; }
    .legacy a { color: var(--gray); text-decoration: none; border-bottom: 1px dashed var(--border); }
    .legacy a:hover { color: var(--blue); border-color: var(--blue); }
    footer { text-align: center; color: var(--gray); font-size: 13px; padding: 0 16px 34px; }
    footer a { color: var(--blue); text-decoration: none; }
    @media (max-width: 600px) { .top img { height: 42px; } .eyebrow { margin-top: 28px; } section { padding: 20px 18px 22px; } }
</style>
</head>
<body>
<header>
    <div class="wrap">
        <div class="top">
            <img src="img/logo-he-black.png" alt="ריטיילומטיקס">
            <div class="today"><?= $h($hello) ?> · <?= $h(date('d/m/Y')) ?></div>
        </div>
        <div class="eyebrow">פורטל השירותים</div>
        <h1>כל השירותים של <em>ריטיילומטיקס</em> במקום אחד</h1>
        <p class="lead">חשבוניות, מוצרים ומחירים, מחירי שוק, רכש וכספים — קיצור דרך לכל כלי.</p>
    </div>
</header>
<main>
    <?php foreach ($groups as $i => $g): ?>
    <section>
        <div class="sec-head"><span class="num"><?= sprintf('%02d', $i + 1) ?></span><h2><?= $h($g['title']) ?></h2></div>
        <div class="grid">
            <?php foreach ($g['items'] as $it): [$name, $desc, $url, $icon] = $it; $flag = $it[4] ?? null; ?>
            <a class="tile" href="<?= $h($url) ?>"<?= str_starts_with($url, 'http') ? ' target="_blank" rel="noopener"' : '' ?>>
                <div class="ico"><?= $icon ?></div>
                <div><b><?= $h($name) ?></b><span><?= $h($desc) ?></span></div>
                <?php if ($flag === 'gateway'): ?><em class="dot <?= $gwUp ? 'on' : 'off' ?>"><?= $gwUp ? 'פועל' : 'כבוי' ?></em><?php endif; ?>
            </a>
            <?php endforeach; ?>
        </div>
    </section>
    <?php endforeach; ?>
    <section>
        <div class="sec-head"><span class="num"><?= sprintf('%02d', count($groups) + 1) ?></span><h2>כלים ותהליכים ישנים</h2></div>
        <div class="legacy">
            <?php foreach ($legacy as [$name, $url]): ?><a href="<?= $h($url) ?>"><?= $h($name) ?></a><?php endforeach; ?>
        </div>
    </section>
</main>
<footer>ריטיילומטיקס · אוטומציה חכמה למגזר הקמעונאי · <a href="https://retailomatics.com/" target="_blank" rel="noopener">retailomatics.com</a></footer>
</body>
</html>
