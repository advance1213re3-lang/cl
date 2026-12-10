<?php
// ============================================================
// cl-config.example.php  （公開用テンプレ・実値は cl-config.php に・gitには置かない）
//   実運用は cl-config.php を作って FTPで a-re.jp/yoyaku/ に設置。
//   .htaccess で cl-config.php への直URLは遮断（config* と同様）。
//   sa.json（SA秘密鍵）は既存の yoyaku/sa.json を流用。
// ============================================================
return [
  'google_sa_json' => __DIR__.'/sa.json',

  // 清掃内装【専用】Supabaseプロジェクト（へやみっけとは別）
  //   publishableキーは公開前提の安全キー。RLSはanon全許可(05_rls_anon・authで本締め)。
  'supabase_url' => 'https://YOUR-PROJECT.supabase.co',
  'supabase_key' => 'sb_publishable_XXXXXXXXXXXXXXXXXXXX',

  // アプリJSが送る共有シークレット（実値はgitに置かない）
  'access_key' => 'clk-XXXXXXXXXXXX',

  'allow_origins' => [
    'https://advance1213re3-lang.github.io',
    'http://127.0.0.1:8777',
    'http://localhost:8777',
  ],

  // テストモード：true の間は全kbnをテスト環境カレンダーへ
  'test_mode' => false,
  'test_calendar' => 'YOUR_TEST_CALENDAR_ID@group.calendar.google.com',

  // kbn → 本番カレンダー（test_mode=false で使用）
  //   ※入居中修繕(shuzen)は「設備日程調整」カレンダーにSAが書き込める方を使う
  'calendars' => [
    'seisou'  => 'YOUR_SEISOU_CALENDAR_ID@group.calendar.google.com',
    'naiso'   => 'YOUR_NAISO_CALENDAR_ID@group.calendar.google.com',
    'setsubi' => 'YOUR_SETSUBI_CALENDAR_ID@group.calendar.google.com',
    'shuzen'  => 'YOUR_SHUZEN_CALENDAR_ID@group.calendar.google.com',
  ],

  'app_url' => 'https://advance1213re3-lang.github.io/cl/app/',
];
