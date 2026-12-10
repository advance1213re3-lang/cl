<?php
// ============================================================
// cl-sync.php  清掃内装アプリ → Googleカレンダー 同期（Phase A）
//   アプリが作業日(work_date)/ロックを保存した直後に POST で呼ぶ。
//   payloadは信用せず、case_work id で新Supabaseから正を再読込してから書く。
//   ロック済は触らない（ロック後はカレンダーが正）。
//   依存：lib_google_cal.php(gc_*) / lib_supabase.php(sb_*) ＝既存流用。
//   設置：a-re.jp/yoyaku/（sa.json 同居）。診断：?selftest=1&key=...
// ============================================================

require __DIR__.'/lib_google_cal.php';   // gc_access_token / gc_http
require __DIR__.'/lib_supabase.php';      // sb_http / sb_headers
$cfg = require __DIR__.'/cl-config.php';

define('CL_LOG', __DIR__.'/.ht_cl_sync_log.txt');
function cl_log($m){ @file_put_contents(CL_LOG, date('Y-m-d H:i:s').' '.$m."\n", FILE_APPEND); }

$KBN_JA = ['seisou'=>'清掃','naiso'=>'内装','setsubi'=>'設備','shuzen'=>'修繕'];

// ---- CORS ----
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, $cfg['allow_origins'], true)) {
  header('Access-Control-Allow-Origin: '.$origin);
  header('Vary: Origin');
}
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Content-Type: application/json; charset=utf-8');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }

function out($arr, $code=200){ http_response_code($code); echo json_encode($arr, JSON_UNESCAPED_UNICODE); exit; }

// ---- 新Supabaseから1行取得（case_no等キー指定）----
function cl_sb_one($cfg, $table, $col, $val){
  $url = rtrim($cfg['supabase_url'],'/').'/rest/v1/'.rawurlencode($table)
       .'?'.rawurlencode($col).'=eq.'.rawurlencode($val).'&limit=1';
  $res = sb_http('GET', $url, sb_headers($cfg));
  if ($res['code'] >= 300) throw new Exception('sb get失敗('.$table.'): '.$res['body']);
  $j = json_decode($res['body'], true);
  return (is_array($j) && isset($j[0])) ? $j[0] : null;
}

// ---- GoogleカレンダーHTTP（一時エラーは短い待機で自動リトライ）----
//   429/5xx/403 rateLimit は同一イベントへの同時書き込み等で出る一過性。待って再試行。
function cl_gc_retry($method, $url, $token, $body=null, $tries=4){
  $res = null;
  for ($i=0; $i<$tries; $i++){
    $res = gc_http($method, $url, $token, $body);
    $c = $res['code'];
    $transient = ($c==429) || ($c>=500)
      || ($c==403 && (strpos($res['body'],'ateLimitExceeded')!==false
                    || strpos($res['body'],'userRateLimitExceeded')!==false
                    || strpos($res['body'],'rateLimit')!==false));
    if (!$transient) return $res;
    usleep(400000 * ($i+1)); // 0.4s,0.8s,1.2s
  }
  return $res;
}

// ---- 終日カレンダーイベント upsert（決定的ID＝case_work idから。二重発火でも重複しない）----
//   イベントidを 'clcev'+workId に固定（base32hex: a-v と 0-9 のみ使用で規約準拠）。
//   同時に何本来ても全員が同一idを狙う→2本目以降は409(既存)になりPATCHで確定＝重複ゼロ。
function cl_cal_upsert($cfg, $calId, $workId, $summary, $desc, $startDate, $endDateExclusive){
  $token = gc_access_token($cfg['google_sa_json']);
  $evId  = 'clcev'.$workId;
  $body = [
    'summary' => $summary,
    'description' => $desc,
    'start' => ['date'=>$startDate],
    'end'   => ['date'=>$endDateExclusive],
  ];
  $base = 'https://www.googleapis.com/calendar/v3/calendars/'.rawurlencode($calId).'/events';
  // ①既存更新を優先（再同期の通常ケース）
  $res = cl_gc_retry('PATCH', $base.'/'.rawurlencode($evId), $token, $body);
  if ($res['code'] < 300) return $evId;
  if ($res['code'] != 404 && $res['code'] != 410) throw new Exception('events.patch失敗: '.$res['body']);
  // ②無い→ID指定でinsert（同時発火でも同一IDなので2本目は409）
  $res = cl_gc_retry('POST', $base, $token, $body + ['id'=>$evId]);
  if ($res['code'] < 300) return $evId;
  if ($res['code'] == 409) {                       // 競合＝他リクエストが先に作成済
    $res = cl_gc_retry('PATCH', $base.'/'.rawurlencode($evId), $token, $body);
    if ($res['code'] < 300) return $evId;
    if ($res['code'] == 404 || $res['code'] == 410) {
      // 直前削除IDの再利用不可(tombstone)→この時だけランダムIDで作成
      $res = cl_gc_retry('POST', $base, $token, $body);
      if ($res['code'] >= 300) throw new Exception('events.insert(fallback)失敗: '.$res['body']);
      $j = json_decode($res['body'], true); return $j['id'] ?? $evId;
    }
    throw new Exception('events.patch(after409)失敗: '.$res['body']);
  }
  throw new Exception('events.insert失敗: '.$res['body']);
}

function cl_cal_delete($cfg, $calId, $eventId){
  if (!$eventId) return;
  $token = gc_access_token($cfg['google_sa_json']);
  $url = 'https://www.googleapis.com/calendar/v3/calendars/'.rawurlencode($calId).'/events/'.rawurlencode($eventId);
  $res = cl_gc_retry('DELETE', $url, $token);
  // 既に無い(404/410)は成功扱い
  if ($res['code'] >= 300 && $res['code'] != 404 && $res['code'] != 410) throw new Exception('events.delete失敗: '.$res['body']);
}

// ---- 入力 ----
$raw = file_get_contents('php://input');
$in = json_decode($raw, true) ?: [];
$selftest = isset($_GET['selftest']);
$key = $in['key'] ?? ($_GET['key'] ?? '');
if ($key !== $cfg['access_key']) out(['ok'=>false,'error'=>'forbidden'], 403);

try {
  if ($selftest) {
    $token = gc_access_token($cfg['google_sa_json']);
    out(['ok'=>true,'selftest'=>true,'token'=>substr($token,0,12).'…','test_mode'=>$cfg['test_mode']]);
  }

  $id = $in['id'] ?? '';
  if ($id === '') out(['ok'=>false,'error'=>'id required'], 400);

  // 正を再読込（payload不信用）
  $w = cl_sb_one($cfg, 'case_works', 'id', $id);
  if (!$w) out(['ok'=>false,'error'=>'case_work not found'], 404);
  $kbn = $w['kbn'] ?? '';
  $calId = $cfg['test_mode'] ? $cfg['test_calendar'] : ($cfg['calendars'][$kbn] ?? null);
  if (!$calId) out(['ok'=>false,'error'=>'no calendar for kbn '.$kbn], 400);

  $eventId = $w['calendar_event_id'] ?? null;
  $evDet   = 'clcev'.$id;   // 決定的ID

  // ロック済＝カレンダーが正。触らない。
  if (!empty($w['locked'])) out(['ok'=>true,'skipped'=>'locked','event_id'=>$eventId]);

  // 作業日が無い → イベント削除＋event_idクリア（決定的ID＋万一の別IDも消す）
  if (empty($w['work_date'])) {
    cl_cal_delete($cfg, $calId, $evDet);
    if ($eventId && $eventId !== $evDet) cl_cal_delete($cfg, $calId, $eventId);
    sb_update($cfg, 'case_works', ['id'=>$id], ['calendar_event_id'=>null]);
    cl_log("DEL id=$id kbn=$kbn");
    out(['ok'=>true,'deleted'=>true]);
  }

  // 案件（親）読込
  $case = cl_sb_one($cfg, 'cases', 'case_no', $w['case_no']);
  $prop = trim(($case['prop'] ?? '').' '.($case['room'] ?? ''));
  $subName = '';
  if (!empty($w['subcontractor_id'])) {
    $sub = cl_sb_one($cfg, 'subcontractors', 'id', $w['subcontractor_id']);
    $subName = $sub['name'] ?? '';
  }
  $summary = '【'.($KBN_JA[$kbn] ?? $kbn).'】'.$prop;
  $descLines = ['案件No: '.$w['case_no']];
  if ($subName) $descLines[] = '業者: '.$subName;
  if (!empty($w['key_info'])) $descLines[] = '鍵: '.$w['key_info'];
  if (!empty($case['address'])) $descLines[] = '住所: '.$case['address'];
  if (!empty($w['note'])) $descLines[] = '備考: '.$w['note'];
  $descLines[] = $cfg['app_url'];
  $desc = implode("\n", $descLines);

  // 終日：end は排他的なので +1日
  $start = $w['work_date'];
  $endSrc = !empty($w['work_end']) ? $w['work_end'] : $w['work_date'];
  $endExcl = date('Y-m-d', strtotime($endSrc.' +1 day'));

  // 万一ストア済IDが決定的IDと違う（旧ランダム/フォールバック）→先に消して1本に収束
  if ($eventId && $eventId !== $evDet) cl_cal_delete($cfg, $calId, $eventId);

  $newId = cl_cal_upsert($cfg, $calId, $id, $summary, $desc, $start, $endExcl);
  if ($newId && $newId !== $eventId) {
    sb_update($cfg, 'case_works', ['id'=>$id], ['calendar_event_id'=>$newId]);
  }
  cl_log("UPS id=$id kbn=$kbn date=$start ev=$newId".($cfg['test_mode']?' TEST':''));
  out(['ok'=>true,'event_id'=>$newId,'calendar'=>$calId,'test_mode'=>$cfg['test_mode']]);

} catch (Exception $e) {
  cl_log('ERROR '.$e->getMessage());
  out(['ok'=>false,'error'=>$e->getMessage()], 500);
}
