<?php
/**
 * Kurage 経営者の制度カレンダー（kseidocal）— MCP サーバー（stdio・1ファイル・依存なし・2026-12-05）。
 *
 * Claude Code / Claude Desktop / Codex などの AI から、画面と同じ制度の変更の一覧を読む。
 *   - seido_calendar … 会社の条件（従業員数・パートがいるか・外注があるか・お客さまと接するか・インボイスの2割特例を使っているか）から、
 *                      関係する制度の変更を施行日の順に（従業員数で日付が変わる項目は、その会社の日付で）。あと何日か・施行済みか
 *   - seido_item     … 1項目のくわしい中身（何が変わるか・会社がやること・省庁の出典）と、国会での直近の議論（国立国会図書館 国会会議録検索システム API・1日キャッシュ）
 * 項目は同じフォルダの php/kseidocal.php の ITEMS と kokkai() をそのまま読む（2か所に書かない）。
 * 外に出るのは seido_item の国会会議録検索 API への問い合わせだけ（キーワードは項目に決めてあるもので、入力は送らない）。入力はどこにも保存しない。
 * 税務・労務・法律の助言ではない。
 *
 * 登録（Claude Code）:
 *   claude mcp add kseidocal -- php /path/to/kseidocal/kseidocal_mcp.php
 * プロトコル: MCP stdio transport（JSON-RPC 2.0・1行1メッセージ）。
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
define('KSEIDOCAL_AS_LIBRARY', true);
$_SERVER['PATH_INFO'] = '';
require __DIR__ . '/php/kseidocal.php';

const KS_NEED = ['emp' => '従業員がいる', 'lt50' => '事業場が50人未満', 'part' => 'パート・アルバイトがいる', 'sub' => '外注・下請けの取引がある', 'face' => 'お客さまと接する仕事がある', 'inv2' => 'インボイスの2割特例を使っている'];

function ks_status(string $date): array
{
    $d = days($date);
    return ['days_left' => $d > 0 ? $d : 0, 'status' => $d > 0 ? 'あと' . $d . '日' : ($d === 0 ? '今日から' : '施行済み（' . (-$d) . '日前）')];
}
function ks_calendar(array $a): array
{
    $emp = isset($a['employees']) ? (int)$a['employees'] : null;
    if ($emp !== null && $emp < 0) { throw new InvalidArgumentException('employees は0以上の人数で入れてください'); }
    $sz = $emp === null ? null : ($emp >= 51 ? '51' : ($emp >= 36 ? '36' : ($emp >= 21 ? '21' : ($emp >= 11 ? '11' : '1'))));
    $on = ['emp' => $emp === null || $emp > 0, 'lt50' => $sz !== '51', 'part' => (bool)($a['has_part_timers'] ?? true), 'sub' => (bool)($a['has_subcontracting'] ?? true),
        'face' => (bool)($a['faces_customers'] ?? true), 'inv2' => (bool)($a['uses_invoice_2wari'] ?? false)];
    $rows = [];
    foreach (ITEMS as $it) {
        $hit = !array_filter($it['need'], fn($n) => empty($on[$n]));
        if (!$hit && empty($a['include_unrelated'])) { continue; }
        $date = $it['date']; $when = $it['when'];
        if (isset($it['size']) && $sz !== null) {
            $date = $it['size'][$sz];
            if ($date === null) { $rows[] = ['slug' => $it['slug'], 'name' => $it['name'], 'category' => $it['cat'], 'date' => null, 'status' => 'すでに対象（51人以上）', 'related' => $hit, 'when' => $when]; continue; }
        }
        $rows[] = ['slug' => $it['slug'], 'name' => $it['name'], 'category' => $it['cat'], 'date' => $date] + ks_status($date)
            + ['related' => $hit, 'because' => array_map(fn($n) => KS_NEED[$n], $it['need']), 'when' => $when, 'todo' => $it['todo']];
    }
    usort($rows, fn($x, $y) => strcmp((string)$x['date'], (string)$y['date']));
    return ['today' => today(), 'company' => ['employees' => $emp] + array_map(fn($v) => $v, $on), 'items' => $rows,
        'note' => '日付は省庁の公式ページで確かめたもの（' . CHECKED . ' 確認）。くわしくは seido_item。税務・労務・法律の助言ではない。'];
}
function ks_item(array $a): array
{
    $it = item((string)($a['slug'] ?? ''));
    if (!$it) { throw new InvalidArgumentException('slug は次のどれかです: ' . implode('・', array_column(ITEMS, 'slug'))); }
    $k = kokkai($it['kokkai']);
    return ['slug' => $it['slug'], 'name' => $it['name'], 'category' => $it['cat'], 'date' => $it['date'], 'when' => $it['when']] + ks_status($it['date'])
        + ['dates_by_employees' => $it['size'] ?? null, 'what' => $it['what'], 'todo' => $it['todo'], 'source' => ['title' => $it['src'][0], 'url' => $it['src'][1]],
           'kokkai' => ['keyword' => $it['kokkai'], 'total_speeches' => $k['total'] ?? null, 'latest' => $k['rows'] ?? [], 'source' => '国立国会図書館 国会会議録検索システム（1日キャッシュ）'],
           'page' => BASE . '/i/' . $it['slug'] . '/'];
}

$B = fn($d) => ['type' => 'boolean', 'description' => $d];
$TOOLS = [
    ['name' => 'seido_calendar', 'description' => '会社に関係する制度の変更（取適法・最低賃金・社会保険の適用拡大・カスハラ対策・ストレスチェック・雇用保険・子ども子育て支援金・インボイスの2割特例など）を施行日の順に。会社の条件から関係するものを選び、従業員数で日付が変わる項目はその会社の日付にする。あと何日か・施行済みか・やること。',
        'inputSchema' => ['type' => 'object', 'properties' => ['employees' => ['type' => 'integer', 'description' => '従業員数（厚生年金保険の被保険者数・法人全体）。省くと規模で日付が変わる項目は最初の日付'],
            'has_part_timers' => $B('パート・アルバイトがいる（既定 true）'), 'has_subcontracting' => $B('外注・下請けの取引がある（既定 true）'),
            'faces_customers' => $B('お客さまと接する仕事がある（既定 true）'), 'uses_invoice_2wari' => $B('インボイスの2割特例を使っている（既定 false）'),
            'include_unrelated' => $B('関係しない項目も含める（related=false で返す）')]]],
    ['name' => 'seido_item', 'description' => '制度の変更1件のくわしい中身。何が変わるか・会社がやること・省庁の出典と、国会での直近の議論（発言の日付・会議・発言者・抜粋・会議録のURL）。',
        'inputSchema' => ['type' => 'object', 'properties' => ['slug' => ['type' => 'string', 'enum' => array_column(ITEMS, 'slug'), 'description' => 'seido_calendar の slug']], 'required' => ['slug']]],
];
$FN = ['seido_calendar' => 'ks_calendar', 'seido_item' => 'ks_item'];

function ks_send(array $o): void { fwrite(STDOUT, json_encode($o, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"); fflush(STDOUT); }

while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === '') { continue; }
    $m = json_decode($line, true);
    if (!is_array($m)) { ks_send(['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Parse error']]); continue; }
    $id = $m['id'] ?? null; $method = (string)($m['method'] ?? '');
    if ($id === null) { continue; }
    if ($method === 'initialize') {
        ks_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['protocolVersion' => (string)($m['params']['protocolVersion'] ?? '2025-06-18'), 'capabilities' => ['tools' => new stdClass()],
            'serverInfo' => ['name' => 'kseidocal', 'version' => '1.0.0'],
            'instructions' => 'Kurage 経営者の制度カレンダー（会社に降ってくる制度の変更を施行日の順に並べ、会社の条件から関係するものを出す）の一覧を読む窓口です。自社に関係する制度の変更と期限を確かめる、来月までにやることをまとめる、社内や顧問先への案内の下書きを作る、といった使い方をします。日付と中身は省庁の出典を添え、税務・労務・法律の助言ではないことを伝えてください。何も書き換えず、入力も保存しません。']]);
    } elseif ($method === 'ping') {
        ks_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => new stdClass()]);
    } elseif ($method === 'tools/list') {
        ks_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => $TOOLS]]);
    } elseif ($method === 'tools/call') {
        $name = (string)($m['params']['name'] ?? ''); $args = (array)($m['params']['arguments'] ?? []);
        if (!isset($FN[$name])) { ks_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => 'この道具は使えません: ' . $name]], 'isError' => true]]); continue; }
        try { $text = json_encode(($FN[$name])($args), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT); $err = false; }
        catch (InvalidArgumentException | TypeError $e) { $text = $e->getMessage(); $err = true; }
        ks_send(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $err]]);
    } else {
        ks_send(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => -32601, 'message' => 'Method not found: ' . $method]]);
    }
}
