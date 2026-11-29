<?php
declare(strict_types=1);

/** Экраны админки. Подключается из public/admin/index.php (там же h(), csrf_field()). */

/* ------------------------------------------------------------------ */
/*  Диалоги                                                            */
/* ------------------------------------------------------------------ */

function view_dialogs(): void
{
    $sc = scenario_active();
    $f = ['channel' => (string)($_GET['channel'] ?? ''), 'state' => (string)($_GET['state'] ?? ''), 'q' => trim((string)($_GET['q'] ?? ''))];
    if (!isset(CHANNEL_NAMES[$f['channel']])) $f['channel'] = '';
    $list = recent_dialogs($f);
    $qs = fn(array $p) => '?' . http_build_query(array_merge(['tab' => 'dialogs'], $f, $p), '', '&amp;');
    ?>
    <nav class="chips">
      <a href="<?= $qs(['channel' => '']) ?>" class="<?= $f['channel'] === '' ? 'on' : '' ?>">Все каналы</a>
      <?php foreach (['web', 'telegram', 'sandbox'] as $ch): ?><a href="<?= $qs(['channel' => $ch]) ?>" class="<?= $f['channel'] === $ch ? 'on' : '' ?>"><?= h(CHANNEL_NAMES[$ch]) ?></a><?php endforeach; ?>
    </nav>
    <form method="get" class="card search">
      <input type="hidden" name="tab" value="dialogs"><input type="hidden" name="channel" value="<?= h($f['channel']) ?>">
      <select name="state" style="width:auto;margin:0"><option value="">Все состояния</option>
        <?php foreach ($sc['states'] as $k => $s): ?><option value="<?= h($k) ?>" <?= $f['state'] === $k ? 'selected' : '' ?>><?= h($s['title'] ?? $k) ?></option><?php endforeach; ?>
      </select>
      <input name="q" value="<?= h($f['q']) ?>" placeholder="Поиск: имя, телефон, @ник, данные слотов">
      <button>Найти</button>
    </form>
    <div class="card">
      <h2>Диалоги (<?= count($list) ?>)</h2>
      <p class="hint">Время — <?= h(tz_label()) ?>. Песочница по умолчанию скрыта.</p>
      <?php if (!$list): ?><p class="hint">Пока нет диалогов.</p><?php else: ?>
      <form method="post" id="exp"><?= csrf_field('dlg_export') ?></form>
      <table class="clients">
        <tr><th class="chk"><input type="checkbox" id="chkall" title="Выделить все" onclick="document.querySelectorAll('input.dchk').forEach(c => c.checked = this.checked); expCount()"></th><th>Клиент</th><th>Канал</th><th>Состояние</th><th>Последнее сообщение</th><th>Сообщ.</th><th>Обновлён</th></tr>
        <?php foreach ($list as $d): $dsc = scenario_for($d); ?>
          <tr onclick="location='?tab=dialogs&id=<?= (int)$d['id'] ?>'">
            <td class="chk" onclick="event.stopPropagation()"><input type="checkbox" class="dchk" name="ids[]" value="<?= (int)$d['id'] ?>" form="exp" onchange="expCount()"></td>
            <td><a href="?tab=dialogs&id=<?= (int)$d['id'] ?>"><?= h(client_display_name($d + ['client_id' => $d['client_id']])) ?></a><br><small class="muted">#<?= (int)$d['id'] ?></small></td>
            <td class="nw"><?= h(CHANNEL_NAMES[$d['channel']] ?? $d['channel']) ?></td>
            <td><span class="badge t-<?= h(sc_state_type($dsc, $d['state'])) ?>"><?= h(sc_state_title($dsc, $d['state'])) ?></span>
              <?= $d['paused_until'] && $d['paused_until'] > now_utc() ? '<br><small class="muted">бот на паузе</small>' : '' ?></td>
            <td><small class="muted"><?= h(ROLE_NAMES[$d['last_role']] ?? '') ?>:</small> <?= h(mb_strimwidth((string)$d['last_text'], 0, 120, '…')) ?></td>
            <td><?= (int)$d['messages'] ?></td>
            <td class="nw"><?= h(fmt_dt($d['last_at'])) ?></td>
          </tr>
        <?php endforeach; ?>
      </table>
      <div class="expbar">
        <button form="exp" id="expbtn" disabled>Скачать выделенные (.zip)</button>
        <span class="hint" id="expinfo">Отметьте диалоги галочками. В архиве — переписка каждого диалога в TXT (с переходами этапов и действиями) и все сообщения таблицей messages.csv.</span>
      </div>
      <script>
      function expCount() {
        const all = document.querySelectorAll('input.dchk'), n = [...all].filter(c => c.checked).length;
        document.getElementById('expbtn').disabled = !n;
        document.getElementById('expbtn').textContent = n ? 'Скачать выделенные: ' + n + ' (.zip)' : 'Скачать выделенные (.zip)';
        const a = document.getElementById('chkall'); a.checked = n && n === all.length; a.indeterminate = n > 0 && n < all.length;
      }
      </script>
      <?php endif; ?>
    </div>
    <?php
}

/** Карточка диалога: переписка + состояние, слоты, таймеры, журналы, управление. Она же — песочница. */
function view_dialog_card(int $id, bool $sandbox): void
{
    try { $d = dialog_load($id); } catch (Throwable $e) { echo '<p class="err">' . h($e->getMessage()) . '</p>'; return; }
    $sc = scenario_for($d);
    $active = scenario_active();
    $c = get_client((int)$d['client_id']);
    $state = sc_state($sc, $d['state']);
    $back = $sandbox ? 'tab=sandbox' : 'tab=dialogs&id=' . $id;
    $msgs = dialog_messages($id, 300);
    $q = fn(string $sql) => db()->query($sql)->fetchAll();
    $transitions = $q("SELECT * FROM transitions WHERE dialog_id = $id ORDER BY id DESC LIMIT 40");
    $actions = $q("SELECT * FROM actions_log WHERE dialog_id = $id ORDER BY id DESC LIMIT 60");
    $timers = $q("SELECT * FROM timers WHERE dialog_id = $id ORDER BY active DESC, id DESC LIMIT 20");
    $llm = $q("SELECT * FROM llm_calls WHERE dialog_id = $id ORDER BY id DESC LIMIT 12");
    $req = (array)($state['slots_required'] ?? []);
    $opt = array_merge((array)($state['slots_optional'] ?? []), (array)($state['slots_collect'] ?? []));
    $paused = $d['paused_until'] && $d['paused_until'] > now_utc();
    ?>
    <?php if (!$sandbox): ?><p><a href="?tab=dialogs">← Все диалоги</a></p><?php endif; ?>
    <?php if ($sc['_id'] !== $active['_id']): ?>
      <div class="warn">Диалог идёт по версии сценария #<?= (int)$sc['_id'] ?> (<?= h($sc['_version']) ?>), активна #<?= (int)$active['_id'] ?>.
        <form method="post" class="inline-btn"><?= csrf_field('dlg_upgrade', ['dialog' => $id, 'back' => $back]) ?><button class="sec">Перевести на активную</button></form></div>
    <?php endif; ?>
    <div class="two">
      <div class="card">
        <h2><?= $sandbox ? 'Песочница' : h(client_display_name($c)) ?> <small class="muted">· диалог #<?= $id ?> · <?= h(CHANNEL_NAMES[$d['channel']] ?? $d['channel']) ?></small>
          <a class="dl" href="?tab=dialogs&export_txt=<?= $id ?>" title="Переписка с переходами этапов, действиями и собранными данными">⬇ Скачать .txt</a></h2>
        <?php if ($sandbox): ?>
          <p class="hint">Пишите как клиент. Ответ идёт по активному сценарию; в Битрикс24 <?= setting('b24_sandbox_live') === '1' && b24_live('sandbox') ? '<b class="bad">пишется по-настоящему</b>' : 'ничего не уходит — в журнале видно, что ушло бы' ?>.</p>
        <?php else: ?>
          <p class="hint"><?= h(trim(implode(' · ', array_filter([$c['phone'], $c['email'], $c['messenger_contact'], $c['tg_username'] ? '@' . $c['tg_username'] : ''])))) ?: 'контактов нет' ?>
            <?php if ((int)$d['lead_id'] > 0): ?> · <a href="<?= h(b24_lead_url((int)$d['lead_id'])) ?>" target="_blank">лид #<?= (int)$d['lead_id'] ?> в Б24</a><?php endif; ?>
            <?php if ((int)$d['deal_id'] > 0): ?> · <a href="<?= h(b24_deal_url((int)$d['deal_id'])) ?>" target="_blank">сделка #<?= (int)$d['deal_id'] ?></a><?php endif; ?>
            <?php if ((int)$d['contact_id'] > 0): ?> · <a href="<?= h(b24_contact_url((int)$d['contact_id'])) ?>" target="_blank">контакт #<?= (int)$d['contact_id'] ?></a><?php endif; ?></p>
          <?php if (dialog_taken($d)): ?><div class="warn">Клиента ведёт менеджер (Битрикс24, сотрудник #<?= dialog_taken($d) ?>): бот молчит, сообщения клиента уходят в ленту сделки.
            <form method="post" class="inline-btn"><?= csrf_field('dlg_return', ['dialog' => $id, 'back' => $back]) ?><button class="sec">Вернуть боту</button></form></div><?php endif; ?>
        <?php endif; ?>
        <div class="chatbox"><div class="chatlog">
          <?php $prevState = null; foreach ($msgs as $m): $a = $m['attachment'] ? jdec($m['attachment']) : null; ?>
            <?php if ($m['state'] !== '' && $m['state'] !== $prevState && $m['role'] === 'assistant'): $prevState = $m['state']; ?>
              <div class="msg system">— <?= h(sc_state_title($sc, $m['state'])) ?> —</div>
            <?php endif; ?>
            <div class="msg <?= h($m['role']) ?>"><small><?= h(ROLE_NAMES[$m['role']] ?? $m['role']) ?> · <?= h(fmt_dt($m['created_at'], 'd.m H:i:s')) ?></small>
              <div class="body"><?php if ($a && ($a['kind'] ?? '') === 'qr'): ?><img src="../qr.php?c=<?= h($a['code']) ?>" alt="QR" style="width:160px;display:block;margin-bottom:6px;border-radius:6px"><?php endif; ?><?= h($m['content']) ?><?php if ($a && ($a['kind'] ?? '') !== 'qr'): ?>
                <br>📎 <?= h($a['name'] ?? 'файл') ?><?php endif; ?></div></div>
          <?php endforeach; ?>
          <span id="end"></span>
        </div></div>
        <?php if ($sandbox): ?>
          <form method="post" enctype="multipart/form-data" class="send-row" data-busy="…">
            <?= csrf_field('sandbox_send', ['back' => $back]) ?>
            <textarea name="text" rows="2" placeholder="Сообщение клиента… (Enter — отправить, Shift+Enter — перенос)" data-submit autofocus></textarea>
            <label title="Файл (резюме)" style="margin:0"><input type="file" name="file" style="width:120px;font-size:12px"></label>
            <button>Отправить</button>
          </form>
          <div class="ctl" style="margin-top:10px">
            <form method="post" onsubmit="return confirm('Начать новый тестовый диалог? Текущий удалится.')"><?= csrf_field('sandbox_new') ?><button class="sec">Новый тестовый диалог</button></form>
            <?php if (b24_configured() && cfg('bitrix_mode') === 'live'): ?>
              <form method="post"><?= csrf_field('sandbox_b24', ['back' => $back, 'on' => setting('b24_sandbox_live') === '1' ? '' : '1']) ?>
                <button class="sec"><?= setting('b24_sandbox_live') === '1' ? 'Отключить запись в Б24 из песочницы' : 'Писать из песочницы в Б24' ?></button></form>
            <?php endif; ?>
          </div>
        <?php else: ?>
          <form method="post" class="send-row"><?= csrf_field('dlg_operator', ['dialog' => $id, 'back' => $back]) ?>
            <textarea name="text" rows="2" placeholder="Ответить клиенту от имени менеджера (бот встанет на паузу)"></textarea><button>Отправить</button></form>
        <?php endif; ?>
      </div>

      <div>
        <div class="card">
          <h2>Состояние: <span class="badge t-<?= h($state['type'] ?? 'conversation') ?>"><?= h($state['title'] ?? $d['state']) ?></span></h2>
          <p class="hint"><code><?= h($d['state']) ?></code> · <?= h($state['type'] ?? 'conversation') ?> · ходов в состоянии: <?= (int)$d['state_turns'] ?><?= !empty($state['max_turns']) ? ' из ' . (int)$state['max_turns'] : '' ?> · с <?= h(fmt_dt($d['state_entered_at'], 'd.m H:i')) ?>
            <?php if ($paused): ?><br><b>Бот на паузе до <?= h(fmt_dt($d['paused_until'], 'H:i')) ?></b>
              <form method="post" class="inline-btn"><?= csrf_field('dlg_unpause', ['dialog' => $id, 'back' => $back]) ?><button class="sec">Снять паузу</button></form><?php endif; ?></p>
          <?php if (!empty($state['goal'])): ?><p class="hint">Цель: <?= h($state['goal']) ?></p><?php endif; ?>
          <?php if (!empty($d['counters']['origin_state'])): ?><p class="hint">Пришли из: <b><?= h(sc_state_title($sc, (string)$d['counters']['origin_state'])) ?></b><?= !empty($d['counters']['origin_reason']) ? ' — ' . h($d['counters']['origin_reason']) : '' ?>. Вопросы по этой теме бот отвечает здесь.</p><?php endif; ?>
          <?php $pz = array_filter(catalog_all(true), fn($p) => product_sales_status($p) !== 'open'); if ($pz): ?>
            <div class="warn" style="font-size:13px">На паузе: <?php foreach ($pz as $p): ?><b><?= h($p['name'] ?? $p['id']) ?></b> (<?= h(SALES_STATUSES[product_sales_status($p)]) ?>, объявление <?= !empty($d['counters']['notice_shown.' . $p['id']]) ? 'отправлено' : 'ещё не отправлялось' ?>) <?php endforeach; ?>
              <?= !empty($d['counters']['pause_ctx']) ? '<br>Сейчас разговор о товаре на паузе — бот отвечает по подробностям и не продаёт.' : '' ?><?= !empty($d['counters']['waitlist']) ? '<br>Клиент в листе ожидания.' : '' ?></div>
          <?php endif; ?>
          <div class="ctl">
            <form method="post"><?= csrf_field('dlg_event', ['dialog' => $id, 'back' => $back]) ?>
              <select name="event">
                <?php foreach (scenario_events($sc) as $ev): ?><option value="<?= h($ev) ?>"><?= h(EVENT_NAMES[$ev] ?? $ev) ?></option><?php endforeach; ?>
              </select><button class="sec">Событие</button></form>
            <form method="post"><?= csrf_field('dlg_ff', ['dialog' => $id, 'back' => $back]) ?>
              <input type="number" name="minutes" value="15" min="1" step="1"><button class="sec">Прошло, мин</button></form>
          </div>
          <div class="ctl">
            <form method="post"><?= csrf_field('dlg_jump', ['dialog' => $id, 'back' => $back]) ?>
              <select name="state"><?php foreach ($sc['states'] as $k => $s): ?><option value="<?= h($k) ?>" <?= $k === $d['state'] ? 'selected' : '' ?>><?= h($s['title'] ?? $k) ?></option><?php endforeach; ?></select>
              <button class="sec" onclick="return confirm('Перевести диалог в это состояние? Выполнятся действия входа (в т. ч. Битрикс).')">Перейти</button></form>
            <form method="post" onsubmit="return confirm('Сбросить состояние и слоты? Переписка останется.')"><?= csrf_field('dlg_reset', ['dialog' => $id, 'back' => $back]) ?><button class="sec">Сброс</button></form>
            <?php if (!$sandbox): ?><form method="post" onsubmit="return confirm('Удалить диалог целиком?')"><?= csrf_field('dlg_delete', ['dialog' => $id]) ?><button class="danger">Удалить</button></form><?php endif; ?>
          </div>
        </div>

        <div class="card">
          <h2>Слоты</h2>
          <p class="hint"><span class="bad">*</span> — обязательные для текущего состояния; подсвечены незаполненные.</p>
          <table class="kv">
            <?php
            $names = array_unique(array_merge($req, $opt, array_keys($d['slots'])));
            foreach ($names as $name):
                $def = sc_slot($sc, $name);
                $v = $d['slots'][$name] ?? null;
                $isReq = in_array($name, $req, true);
                $filled = slot_filled($v ?? ($def['default'] ?? null), $def);
            ?>
              <tr class="<?= $isReq ? 'req' : '' ?> <?= $isReq && !$filled ? 'miss' : '' ?>"><td><?= h($name) ?></td>
                <td><?= $v === null ? '<span class="empty">—</span>' : h(value_text($v)) ?><?php if (is_array($v) && isset($v['file'])): ?> <small class="muted">(<?= round(($v['size'] ?? 0) / 1024) ?> КБ)</small><?php endif; ?></td></tr>
            <?php endforeach; ?>
          </table>
          <details><summary>Записать слот вручную</summary>
            <form method="post" class="ctl" style="margin-top:8px"><?= csrf_field('dlg_slot', ['dialog' => $id, 'back' => $back]) ?>
              <select name="slot"><?php foreach (array_keys((array)($sc['slots'] ?? [])) as $n): ?><option><?= h($n) ?></option><?php endforeach; ?></select>
              <input name="value" placeholder="значение (пусто — очистить)" style="width:180px"><button class="sec">Записать</button></form>
          </details>
          <?php if ($d['counters']): ?><p class="hint" style="margin-top:8px">Счётчики: <?= h(implode(', ', array_map(fn($k, $v) => "$k=$v", array_keys($d['counters']), $d['counters']))) ?></p><?php endif; ?>
        </div>

        <div class="card">
          <h2>Таймеры</h2>
          <?php if (!$timers): ?><p class="hint">Нет.</p><?php else: ?>
          <table class="feed">
            <?php foreach ($timers as $t): $spec = jdec($t['spec']); ?>
              <tr><td class="t"><?= h(fmt_dt($t['fire_at'], 'd.m H:i')) ?></td>
                <td><b><?= h($t['timer_id']) ?></b> <small class="muted">(<?= h(sc_state_title($sc, $t['state'])) ?>)</small><br>
                  <small><?= h(isset($spec['action']['say']) ? '«' . mb_strimwidth((string)$spec['action']['say'], 0, 60, '…') . '»' : 'событие ' . ($spec['action']['event'] ?? '?')) ?></small></td>
                <td><?= $t['active'] ? '<span class="st st-new">ждёт</span>' : '<small class="muted">' . h($t['result']) . '</small>' ?></td></tr>
            <?php endforeach; ?>
          </table><?php endif; ?>
        </div>

        <div class="card">
          <h2>Переходы</h2>
          <?php if (!$transitions): ?><p class="hint">Пока не было.</p><?php else: ?>
          <table class="feed">
            <?php foreach ($transitions as $t): ?>
              <tr><td class="t"><?= h(fmt_dt($t['created_at'], 'H:i:s')) ?></td>
                <td><?= h(sc_state_title($sc, $t['from_state'])) ?> <span class="arrow">→</span> <b><?= h(sc_state_title($sc, $t['to_state'])) ?></b><br><small class="muted"><?= h($t['reason']) ?></small></td></tr>
            <?php endforeach; ?>
          </table><?php endif; ?>
        </div>

        <div class="card">
          <h2>Действия и инструменты</h2>
          <?php if (!$actions): ?><p class="hint">Пока не было.</p><?php else: ?>
          <table class="feed">
            <?php foreach ($actions as $a): ?>
              <tr><td class="t"><?= h(fmt_dt($a['created_at'], 'H:i:s')) ?></td>
                <td class="<?= $a['ok'] ? '' : 'fail' ?>"><b><?= h($a['action']) ?></b> — <?= h(mb_strimwidth($a['result'], 0, 220, '…')) ?>
                  <?php if ($a['params'] !== ''): ?><details><summary><small>параметры</small></summary><pre><?= h(json_encode(json_decode($a['params'], true), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></pre></details><?php endif; ?></td></tr>
            <?php endforeach; ?>
          </table><?php endif; ?>
        </div>

        <div class="card">
          <h2>Вызовы модели</h2>
          <p class="hint">classify — разбор реплики (интент и слоты), respond — ответ клиенту. Последние 12.</p>
          <?php foreach ($llm as $l): $req = jdec($l['request']); ?>
            <details><summary><small class="muted"><?= h(fmt_dt($l['created_at'], 'H:i:s')) ?></small> <b><?= h($l['kind']) ?></b> · <?= (int)$l['tokens'] ?> ток. · <?= round($l['ms'] / 1000, 1) ?> с<?= $l['error'] ? ' · <span class="bad">' . h($l['error']) . '</span>' : '' ?></summary>
              <p class="hint" style="margin-top:6px">Ответ модели:</p><pre><?= h(pretty_json_or_text($l['response'])) ?></pre>
              <p class="hint">Что ушло в модель:</p>
              <?php foreach ((array)($req['messages'] ?? []) as $m): if (!is_array($m)) continue; ?>
                <pre><b><?= h($m['role'] ?? '') ?>:</b> <?= h(is_string($m['content'] ?? null) ? $m['content'] : jenc($m['tool_calls'] ?? $m['content'] ?? '')) ?></pre>
              <?php endforeach; ?>
            </details>
          <?php endforeach; ?>
          <?php if (!$llm): ?><p class="hint">Пока не было.</p><?php endif; ?>
        </div>
      </div>
    </div>
    <?php
}

const EVENT_NAMES = [
    'payment.paid' => 'оплата прошла', 'payment.failed' => 'оплата не прошла', 'payment_timeout' => 'истекло время оплаты',
    'manager_took_over' => 'менеджер взял диалог', 'followup_due' => 'пора напомнить (отложено)', 'turn_limit_exceeded' => 'лимит ходов',
    'invoice_sent' => 'счёт отправлен', 'operator_message' => 'оператор написал', 'client_message' => 'клиент написал',
];

/** События, упомянутые в сценарии (для выпадающего списка). */
function scenario_events(array $sc): array
{
    $ev = [];
    $walk = function ($v) use (&$walk, &$ev) {
        if (!is_array($v)) return;
        if (isset($v['event']) && is_string($v['event'])) $ev[$v['event']] = true;
        foreach ($v as $x) $walk($x);
    };
    $walk($sc['states'] ?? []);
    $walk($sc['global_transitions'] ?? []);
    unset($ev['client_message'], $ev['operator_message'], $ev['invoice_sent']);
    return array_keys($ev);
}

function pretty_json_or_text(string $s): string
{
    $j = json_decode($s, true);
    return is_array($j) ? (string)json_encode($j, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : $s;
}

/* ------------------------------------------------------------------ */
/*  Сценарий                                                           */
/* ------------------------------------------------------------------ */

function view_scenario(array $view): void
{
    $sc = scenario_active();
    [$E, $W] = $view['report'] ?? scenario_validate($sc);
    $json = $view['json'] ?? json_encode(array_diff_key($sc, ['_id' => 1, '_version' => 1]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    $todos = scenario_todos($sc);
    ?>
    <div class="card">
      <h2>Активный сценарий: <?= h($sc['meta']['name'] ?? '') ?> <small class="muted">v<?= h($sc['meta']['version'] ?? '') ?> · версия #<?= (int)$sc['_id'] ?></small></h2>
      <p class="hint">Новые диалоги идут по активной версии; начатые — по своей (в карточке диалога его можно перевести на активную).
        <?= !empty($sc['settings']['test_mode']) ? '<b>Тестовый режим:</b> счета демонстрационные.' : '' ?></p>
      <table class="states">
        <tr><th>Состояние</th><th>Тип</th><th>Переходы</th><th>Действия</th></tr>
        <?php foreach ($sc['states'] as $k => $s): ?>
          <tr><td><b><?= h($s['title'] ?? $k) ?></b><br><code><?= h($k) ?></code></td><td><span class="badge t-<?= h($s['type'] ?? 'conversation') ?>"><?= h($s['type'] ?? 'conversation') ?></span></td>
            <td><?php foreach ((array)($s['transitions'] ?? []) as $t): ?><div><span class="arrow">→</span> <b><?= h($t['to'] ?? '·') ?></b> <small class="muted"><?= h(cond_text((array)($t['on'] ?? []))) ?></small></div><?php endforeach; ?></td>
            <td><small><?= h(implode(', ', array_map(fn($a) => $a['action'] ?? '?', array_merge((array)($s['on_enter'] ?? []), (array)($s['on_exit'] ?? []))))) ?><?= !empty($s['timers']) ? '<br>⏱ ' . h(implode(', ', array_column($s['timers'], 'id'))) : '' ?></small></td></tr>
        <?php endforeach; ?>
        <tr><td colspan="4" class="muted"><small>Глобальные (из любого состояния): <?php foreach ((array)($sc['global_transitions'] ?? []) as $t): ?>· <?= h(cond_text((array)($t['on'] ?? []))) ?> → <?= h($t['to'] ?? ($t['action'] ?? '')) ?> <?php endforeach; ?></small></td></tr>
      </table>
    </div>
    <?php if ($todos): ?>
      <details class="card"><summary>Не заполнено в сценарии (TODO): <?= count($todos) ?></summary>
        <ul class="list"><?php foreach ($todos as [$p, $v]): ?><li><code><?= h($p) ?></code> — <?= h($v) ?></li><?php endforeach; ?></ul>
      </details>
    <?php endif; ?>

    <form method="post" enctype="multipart/form-data" class="card">
      <?= csrf_field('scenario_save') ?>
      <h2>Редактор</h2>
      <?php if (!empty($view['error'])): ?><p class="err" style="white-space:pre-wrap"><?= h($view['error']) ?></p><?php endif; ?>
      <?php if ($E || $W): ?>
        <div class="<?= $E ? 'err' : 'warn' ?>">
          <?= $E ? '<b>Ошибки (сохранить нельзя):</b><ul class="list">' . implode('', array_map(fn($x) => '<li>' . h($x) . '</li>', $E)) . '</ul>' : '' ?>
          <?= $W ? '<details><summary>Предупреждения: ' . count($W) . '</summary><ul class="list">' . implode('', array_map(fn($x) => '<li>' . h($x) . '</li>', $W)) . '</ul></details>' : '' ?>
        </div>
      <?php elseif (isset($view['report'])): ?><p class="ok">Проверка пройдена.</p><?php endif; ?>
      <textarea name="json" class="code" spellcheck="false"><?= h($json) ?></textarea>
      <div class="grid" style="margin-top:10px">
        <label>Комментарий к версии<input name="note" placeholder="что поменяли"></label>
        <label>…или загрузить файл JSON<input type="file" name="file" accept=".json,application/json"></label>
      </div>
      <label class="row"><input type="checkbox" name="activate" value="1" checked> Сделать активной сразу</label>
      <button>Сохранить как новую версию</button>
      <button class="sec" formaction="?tab=scenario" name="do" value="scenario_check">Только проверить</button>
    </form>

    <div class="card">
      <h2>Версии</h2>
      <table>
        <tr><th>#</th><th>Версия</th><th>Комментарий</th><th>Кто</th><th>Когда</th><th>Диалогов</th><th></th></tr>
        <?php foreach (scenario_versions() as $v): ?>
          <tr class="<?= $v['active'] ? '' : 'off' ?>"><td><?= (int)$v['id'] ?></td><td><?= h($v['version']) ?></td><td><?= h($v['note']) ?></td><td><?= h($v['created_by']) ?></td>
            <td class="nw"><?= h(fmt_dt($v['created_at'])) ?></td><td><?= (int)$v['dialogs'] ?></td>
            <td><?php if ($v['active']): ?><span class="st st-done">активна</span><?php else: ?>
              <form method="post"><?= csrf_field('scenario_activate', ['id' => $v['id']]) ?><button class="sec" style="margin:0">Сделать активной</button></form><?php endif; ?></td></tr>
        <?php endforeach; ?>
      </table>
    </div>
    <?php
}

/* ------------------------------------------------------------------ */
/*  Каталог                                                            */
/* ------------------------------------------------------------------ */

function catalog_from_post(array $p): array
{
    $rows = function (string $key, array $cols) use ($p): array {
        $out = [];
        $data = (array)($p[$key] ?? []);
        $n = count((array)($data[$cols[0]] ?? []));
        for ($i = 0; $i < $n; $i++) {
            $r = [];
            foreach ($cols as $c) $r[$c] = trim(str_replace("\r\n", "\n", (string)($data[$c][$i] ?? '')));
            if ($r[$cols[0]] === '') continue;
            $out[] = $r;
        }
        return $out;
    };
    $variants = $rows('v', ['id', 'name', 'price', 'currency', 'bank_fee', 'props']);
    foreach ($variants as &$v) {
        $v['id'] = strtolower(preg_replace('/[^a-z0-9_]/i', '_', $v['id']));
        if ($v['currency'] === '') unset($v['currency']);
        $v['props'] = props_norm($v['props']);
    }
    unset($v);
    $options = $rows('o', ['id', 'name', 'type', 'price_delta', 'bank_fee', 'values']);
    foreach ($options as &$o) {
        $o['id'] = strtolower(preg_replace('/[^a-z0-9_]/i', '_', $o['id']));
        $o['values'] = array_values(array_filter(array_map('trim', explode(',', $o['values']))));
        if ($o['type'] !== 'choice') unset($o['values']);
    }
    unset($o);
    $params = trim((string)($p['params'] ?? ''));
    $paramsArr = $params === '' ? [] : json_decode($params, true);
    if (!is_array($paramsArr)) throw new RuntimeException('Параметры — должен быть JSON-объект (или пусто): ' . json_last_error_msg());
    $txt = fn(string $k) => trim(str_replace("\r\n", "\n", (string)($p[$k] ?? '')));
    return [
        'id' => str_replace('-', '_', strtolower(trim((string)$p['id']))),
        'name' => trim((string)$p['name']) ?: trim((string)$p['id']),
        'section' => (string)$p['section'],
        'active' => !empty($p['active']),
        'currency' => (string)($p['currency'] ?? 'RUB'),
        'price' => $txt('price'),
        'price_per' => ($p['price_per'] ?? 'order') === 'participant' ? 'participant' : 'order',
        'sale_mode' => ($p['sale_mode'] ?? 'bot') === 'manager' ? 'manager' : 'bot',
        'fit' => $txt('fit'),
        'limits' => $txt('limits'),
        'documents' => $txt('documents'),
        'process' => $txt('process'),
        'props' => props_norm($txt('props')),
        'variants' => $variants,
        'options' => $options,
        'params' => $paramsArr,
        'bot_info' => $txt('bot_info'),
        'sales_status' => isset(SALES_STATUSES[$p['sales_status'] ?? '']) ? (string)$p['sales_status'] : 'open',
        'pause_notice' => $txt('pause_notice'),
        'pause_details' => $txt('pause_details'),
        '_sort' => (int)($p['sort'] ?? 100),
    ];
}

/** Характеристики тарифа текстом; старые поля «Срок» / «Что входит» показываются как характеристики. */
function variant_props_text(array $v): string
{
    $props = props_norm($v['props'] ?? []);
    if (!empty($v['term'])) $props[] = ['Срок', (string)$v['term']];
    if (!empty($v['includes'])) $props[] = ['Что входит', (string)$v['includes']];
    return props_text($props);
}

/** Какие состояния сценария опираются на раздел каталога. */
function section_users(string $code): array
{
    $out = [];
    foreach (scenario_active()['states'] as $k => $s) foreach ((array)($s['knowledge'] ?? []) as $ref) {
        if (!is_string($ref) || !str_starts_with($ref, 'catalog:')) continue;
        $sec = normalize_section(substr($ref, 8));
        if ($code === $sec || str_starts_with($code, $sec . '/')) $out[] = $s['title'] ?? $k;
    }
    return array_values(array_unique($out));
}

function view_catalog(): void
{
    $all = catalog_all();
    $secs = sections_all();
    $id = (string)($_GET['id'] ?? '');
    $secSel = (string)($_GET['sec'] ?? '');
    $rep = $_SESSION['import_report'] ?? null; unset($_SESSION['import_report']);
    $p = $id === 'new' ? ['id' => '', 'name' => '', 'section' => $secSel ?: 'general', 'active' => true, 'currency' => 'RUB', 'price' => null, 'price_per' => 'order', 'variants' => [], 'options' => [], 'props' => [], 'params' => [], 'bot_info' => '', '_sort' => 100] : ($all[$id] ?? null);
    $list = $secSel !== '' ? array_filter($all, fn($x) => $x['section'] === $secSel) : $all;
    ?>
    <div class="card">
      <h2>Каталог</h2>
      <p class="hint">Цены и условия бот берёт только отсюда. Сумму счёта считает программа: (наша цена тарифа или товара + опции) × участники, если цена «за участника». Пустая цена — бот говорит «стоимость уточнит менеджер» и счёт не выставляет. «Плата банку» — справочно для клиента, в счёт не входит. По характеристикам бот подбирает товар и объясняет выбор.</p>
      <p class="tabs-inline">Разделы:
        <a href="?tab=catalog" class="<?= $secSel === '' ? 'on' : '' ?>">все (<?= count($all) ?>)</a>
        <?php foreach ($secs as $s): $n = count(array_filter($all, fn($x) => $x['section'] === $s['code'])); ?>
          · <a href="?tab=catalog&sec=<?= urlencode($s['code']) ?>" class="<?= $secSel === $s['code'] ? 'on' : '' ?>"><?= h($s['name'] !== '' ? $s['name'] : $s['code']) ?> (<?= $n ?>)</a>
        <?php endforeach; ?>
      </p>
      <table class="clients">
        <tr><th>Товар</th><th>Раздел</th><th>Наша цена / тарифы</th><th>Продаёт</th><th>Обновлён</th></tr>
        <?php foreach ($list as $x): $cur = (string)($x['currency'] ?? 'RUB'); ?>
          <tr class="<?= $x['active'] ? '' : 'off' ?>" onclick="location='?tab=catalog&id=<?= urlencode($x['id']) ?>'">
            <td><a href="?tab=catalog&id=<?= urlencode($x['id']) ?>"><?= h($x['name'] ?? $x['id']) ?></a><br><code><?= h($x['id']) ?></code></td>
            <td><?= h($x['section']) ?></td>
            <td><small><?= isset($x['price']) && $x['price'] !== null ? '<b>' . h(money_fmt((float)$x['price'], $cur)) . '</b>' . (!empty($x['variants']) ? '; ' : '') : '' ?><?= h(implode('; ', array_map(fn($v) => ($v['name'] ?? $v['id']) . (isset($v['price']) && $v['price'] !== null ? ' — ' . money_fmt((float)$v['price'], (string)($v['currency'] ?? $cur)) : ''), $x['variants'] ?? []))) ?></small></td>
            <td><?= ($x['sale_mode'] ?? 'bot') === 'manager' ? 'менеджер' : 'бот' ?><?= product_sales_status($x) !== 'open' ? '<br><b class="bad">' . h(SALES_STATUSES[product_sales_status($x)]) . '</b>' : '' ?></td>
            <td class="nw"><?= h(fmt_dt($x['_updated'])) ?></td></tr>
        <?php endforeach; ?>
      </table>
      <p><a href="?tab=catalog&id=new<?= $secSel !== '' ? '&sec=' . urlencode($secSel) : '' ?>">+ Добавить товар</a></p>
    </div>

    <div class="card">
      <h2>Excel</h2>
      <p class="hint">Листы: «Продукты» (по строке на товар), «Тарифы», «Характеристики» (строки — характеристики, колонки — коды товаров), «Опции», «Вопросы». Ячейки, начинающиеся с «?», — пометки для себя, бот их не видит. Товары с тем же кодом перезаписываются, остальные не трогаются.</p>
      <p><a href="?tab=catalog&export=<?= urlencode($secSel) ?>">⬇ Скачать <?= $secSel !== '' ? 'раздел «' . h($secSel) . '»' : 'весь каталог' ?> (.xlsx)</a></p>
      <form method="post" enctype="multipart/form-data" data-busy="Загружаю каталог…">
        <?= csrf_field('catalog_import') ?>
        <label>Файл .xlsx<input type="file" name="file" accept=".xlsx" required></label>
        <label class="row"><input type="checkbox" name="prune" value="1"> Удалить из разделов файла товары, которых в файле нет</label>
        <button>Загрузить</button>
      </form>
      <?php if ($rep): ?>
        <p class="hint" style="margin-top:10px">Последняя загрузка: товаров <?= (int)$rep['products'] ?>, тарифов <?= (int)$rep['variants'] ?>, опций <?= (int)$rep['options'] ?>, вопросов <?= (int)$rep['questions'] ?>.</p>
        <?php if ($rep['warnings']): ?><ul class="warn"><?php foreach ($rep['warnings'] as $w): ?><li><?= h($w) ?></li><?php endforeach; ?></ul><?php endif; ?>
      <?php endif; ?>
    </div>

    <?php if ($secSel !== '' && !$p): $s = section_get($secSel); $users = section_users($secSel); ?>
    <form method="post" class="card">
      <?= csrf_field('section_save', ['code' => $secSel]) ?>
      <h2>Раздел <code><?= h($secSel) ?></code></h2>
      <p class="hint">Используют состояния: <?= $users ? h(implode(', ', $users)) : '<span class="bad">ни одно (в сценарии нет knowledge «catalog:' . h($secSel) . '»)</span>' ?>.
        Вопросы — подсказки боту, что влияет на подбор (не анкета): он выводит ответы из разговора, а спрашивает только самое важное — «Важный: да» (без ответа рекомендация может оказаться неверной), не больше лимита сценария до рекомендации. Код — латиница (станет полем <code>q.<?= h($secSel) ?>.код</code>).</p>
      <label>Название раздела<input name="name" value="<?= h($s['name']) ?>" placeholder="Зарубежные карты"></label>
      <table class="vtab" id="qt">
        <tr><th>Код</th><th>Вопрос клиенту</th><th>Варианты ответа</th><th>На что влияет</th><th>Важный</th><th></th></tr>
        <?php foreach (array_merge($s['questions'], [[]]) as $q): ?>
          <tr><td><input name="q[code][]" value="<?= h($q['code'] ?? '') ?>" style="width:110px"></td>
            <td><textarea name="q[question][]" rows="2"><?= h($q['question'] ?? '') ?></textarea></td>
            <td><textarea name="q[options][]" rows="2"><?= h($q['options'] ?? '') ?></textarea></td>
            <td><textarea name="q[affects][]" rows="2"><?= h($q['affects'] ?? '') ?></textarea></td>
            <td><select name="q[critical][]"><option value="">нет</option><option value="1"<?= !empty($q['critical']) ? ' selected' : '' ?>>да</option></select></td>
            <td><button type="button" class="sec" onclick="this.closest('tr').remove()">✕</button></td></tr>
        <?php endforeach; ?>
      </table>
      <button type="button" class="sec" onclick="addRow('qt')">+ вопрос</button>
      <button>Сохранить раздел</button>
    </form>
    <?php endif; ?>

    <?php if (!$p) { catalog_rows_script(); return; } $cur = (string)($p['currency'] ?? 'RUB'); ?>
    <form method="post" class="card">
      <?= csrf_field('catalog_save', ['orig_id' => $p['id']]) ?>
      <h2><?= $p['id'] === '' ? 'Новый товар' : h($p['name'] ?? $p['id']) ?></h2>
      <div class="grid">
        <label>Код (латиница)<input name="id" value="<?= h($p['id']) ?>" required pattern="[A-Za-z0-9_\-]{2,40}" title="Латиница, цифры, _ (2–40 символов). Заглавные станут строчными." oninput="this.value=this.value.toLowerCase().replace(/-/g,'_')"></label>
        <label>Название<input name="name" value="<?= h($p['name'] ?? '') ?>"></label>
        <label>Раздел<input name="section" value="<?= h($p['section']) ?>" list="catsecs" placeholder="cards / green_card / visa"><datalist id="catsecs"><?php foreach ($secs as $s): ?><option value="<?= h($s['code']) ?>"><?php endforeach; ?></datalist></label>
        <label>Наша цена<input name="price" value="<?= h(isset($p['price']) && $p['price'] !== null ? (string)$p['price'] : '') ?>" placeholder="пусто — уточнит менеджер"></label>
        <label>Валюта<select name="currency"><?php foreach (['RUB', 'USD', 'EUR'] as $c): ?><option <?= $cur === $c ? 'selected' : '' ?>><?= $c ?></option><?php endforeach; ?></select></label>
        <label>Цена указана<select name="price_per"><option value="order">за заказ</option><option value="participant" <?= ($p['price_per'] ?? '') === 'participant' ? 'selected' : '' ?>>за каждого участника</option></select></label>
        <label>Кто продаёт<select name="sale_mode"><option value="bot">бот выставляет счёт</option><option value="manager" <?= ($p['sale_mode'] ?? '') === 'manager' ? 'selected' : '' ?>>менеджер (бот только консультирует)</option></select></label>
        <label>Порядок<input name="sort" value="<?= (int)($p['_sort'] ?? 100) ?>"></label>
        <label class="row" style="margin-top:28px"><input type="checkbox" name="active" value="1" <?= !empty($p['active']) ? 'checked' : '' ?>> Активен (бот предлагает)</label>
      </div>
      <div class="grid">
        <label>Кому подходит<textarea name="fit" rows="3" style="font-family:inherit"><?= h($p['fit'] ?? '') ?></textarea></label>
        <label>Ограничения / кому не подходит<textarea name="limits" rows="3" style="font-family:inherit"><?= h($p['limits'] ?? '') ?></textarea></label>
        <label>Документы<textarea name="documents" rows="3" style="font-family:inherit"><?= h($p['documents'] ?? '') ?></textarea></label>
        <label>Как оформляется<textarea name="process" rows="3" style="font-family:inherit"><?= h($p['process'] ?? '') ?></textarea></label>
      </div>
      <label>Характеристики — по строке «Название: значение» (платёжная система, валюты, кешбэк, бизнес-залы, пополнение…)<textarea name="props" rows="6"><?= h(props_text($p['props'] ?? [])) ?></textarea></label>
      <h2 style="margin-top:8px">Тарифы <small class="muted">— выбирается один; пустая цена = наша цена товара</small></h2>
      <table class="vtab" id="vt">
        <tr><th>Код</th><th>Название</th><th>Наша цена</th><th>Валюта</th><th>Плата банку</th><th>Характеристики тарифа («Название: значение»)</th><th></th></tr>
        <?php foreach (array_merge($p['variants'] ?? [], [[]]) as $v): ?>
          <tr><td><input name="v[id][]" value="<?= h($v['id'] ?? '') ?>" style="width:100px"></td><td><input name="v[name][]" value="<?= h($v['name'] ?? '') ?>"></td>
            <td><input name="v[price][]" value="<?= h(isset($v['price']) && $v['price'] !== null ? (string)$v['price'] : '') ?>" style="width:90px" placeholder="как у товара"></td>
            <td><input name="v[currency][]" value="<?= h($v['currency'] ?? '') ?>" style="width:55px" placeholder="—"></td>
            <td><input name="v[bank_fee][]" value="<?= h($v['bank_fee'] ?? '') ?>" style="width:120px"></td>
            <td><textarea name="v[props][]" rows="2"><?= h(variant_props_text($v)) ?></textarea></td>
            <td><button type="button" class="sec" onclick="this.closest('tr').remove()">✕</button></td></tr>
        <?php endforeach; ?>
      </table>
      <button type="button" class="sec" onclick="addRow('vt')">+ тариф</button>
      <h2 style="margin-top:14px">Опции <small class="muted">— можно несколько</small></h2>
      <table class="vtab" id="ot">
        <tr><th>Код</th><th>Название</th><th>Тип</th><th>Наша надбавка</th><th>Плата банку</th><th>Значения (для «выбор»)</th><th></th></tr>
        <?php foreach (array_merge($p['options'] ?? [], [[]]) as $o): ?>
          <tr><td><input name="o[id][]" value="<?= h($o['id'] ?? '') ?>" style="width:100px"></td><td><input name="o[name][]" value="<?= h($o['name'] ?? '') ?>"></td>
            <td><select name="o[type][]"><option value="addon">доплата</option><option value="choice" <?= ($o['type'] ?? '') === 'choice' ? 'selected' : '' ?>>выбор</option></select></td>
            <td><input name="o[price_delta][]" value="<?= h(isset($o['price_delta']) && $o['price_delta'] !== null ? (string)$o['price_delta'] : '') ?>" style="width:90px" placeholder="0"></td>
            <td><input name="o[bank_fee][]" value="<?= h($o['bank_fee'] ?? '') ?>" style="width:120px"></td>
            <td><input name="o[values][]" value="<?= h(implode(', ', (array)($o['values'] ?? []))) ?>" placeholder="RUB, USD"></td>
            <td><button type="button" class="sec" onclick="this.closest('tr').remove()">✕</button></td></tr>
        <?php endforeach; ?>
      </table>
      <button type="button" class="sec" onclick="addRow('ot')">+ опция</button>
      <h2 style="margin-top:14px">Статус продаж</h2>
      <div class="grid">
        <label>Статус продаж<select name="sales_status"><?php foreach (SALES_STATUSES as $k => $v): ?><option value="<?= $k ?>" <?= ($p['sales_status'] ?? 'open') === $k ? 'selected' : '' ?>><?= h($v) ?></option><?php endforeach; ?></select></label>
      </div>
      <p class="hint">«Активен» — бот знает о товаре; «Статус продаж» — можно ли продавать. На паузе бот один раз отправляет объявление дословно, отвечает по подробностям, счёт и анкету не выдаёт и предлагает другие варианты. Если на паузе часть товаров раздела — бот подбирает из остальных; если все — возвращает разговор к другим услугам.</p>
      <label>Объявление (отправляется клиенту слово в слово)<textarea name="pause_notice" rows="4" style="font-family:inherit"><?= h($p['pause_notice'] ?? '') ?></textarea></label>
      <label>Подробности для ответов на вопросы во время паузы<textarea name="pause_details" rows="6" style="font-family:inherit"><?= h($p['pause_details'] ?? '') ?></textarea></label>
      <label style="margin-top:14px">Для бота — что ещё важно знать о товаре<textarea name="bot_info" rows="5" style="font-family:inherit"><?= h($p['bot_info'] ?? '') ?></textarea></label>
      <label>Параметры (JSON) — период регистрации, акции и т. п.<textarea name="params" rows="6"><?= h(!empty($p['params']) ? json_encode($p['params'], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : '') ?></textarea></label>
      <button>Сохранить</button>
    </form>
    <?php if ($p['id'] !== ''): ?>
      <form method="post" class="inline" onsubmit="return confirm('Удалить товар из каталога?')"><?= csrf_field('catalog_delete', ['id' => $p['id']]) ?><button class="danger">Удалить товар</button></form>
    <?php endif; ?>
    <?php
    catalog_rows_script();
}

function catalog_rows_script(): void
{
    ?><script>
    function addRow(id) {
      const t = document.getElementById(id), last = t.rows[t.rows.length - 1], r = last.cloneNode(true);
      r.querySelectorAll('input,textarea').forEach(i => i.value = ''); r.querySelectorAll('select').forEach(s => s.selectedIndex = 0); t.tBodies[0].appendChild(r);
    }
    </script><?php
}

/* ------------------------------------------------------------------ */
/*  Материалы                                                          */
/* ------------------------------------------------------------------ */

function view_docs(array $view): void
{
    $docs = db()->query('SELECT * FROM documents ORDER BY section, id DESC')->fetchAll();
    $sc = scenario_active();
    // разделы, которые ждёт сценарий
    $wanted = [];
    foreach ($sc['states'] as $k => $s) foreach ((array)($s['knowledge'] ?? []) as $ref) {
        if (!str_starts_with($ref, 'kb/')) continue;
        $sec = normalize_section(preg_replace('/\{\{[^}]+\}\}/', '<страна>', $ref));
        $wanted[$sec][] = $s['title'] ?? $k;
    }
    $have = array_column(kb_sections(), null, 'section');
    $known = array_unique(array_merge(array_keys($have), array_filter(array_keys($wanted), fn($s) => !str_contains($s, '<'))));
    sort($known);
    ?>
    <div class="card">
      <h2>Разделы базы знаний</h2>
      <p class="hint">Каждое состояние ищет только в своих разделах (поле <code>knowledge</code> сценария). Раздел включает вложенные: <code>visa</code> → <code>visa/italy</code>. Для визы по стране: <code>visa/&lt;страна&gt;</code> — страна как её называет клиент (например <code>visa/италия</code>).</p>
      <table>
        <tr><th>Раздел</th><th>Кто использует</th><th>Материалов</th></tr>
        <?php foreach (array_unique(array_merge(array_keys($wanted), array_keys($have))) as $s): ?>
          <tr><td><code><?= h($s) ?></code></td><td><small><?= h(implode(', ', array_unique($wanted[$s] ?? []))) ?: '<span class="muted">не используется сценарием</span>' ?></small></td>
            <td><?= isset($have[$s]) ? (int)$have[$s]['docs'] . ' (' . (int)$have[$s]['chunks'] . ' фрагм.)' : '<span class="bad">пусто</span>' ?></td></tr>
        <?php endforeach; ?>
      </table>
    </div>
    <?php
    $noteId = (int)($_GET['note'] ?? 0);
    $note = ['id' => 0, 'title' => '', 'section' => '', 'body' => '', 'trust' => 'main'];
    if ($noteId > 0) {
        $st = db()->prepare("SELECT * FROM documents WHERE id = ? AND format = 'note'");
        $st->execute([$noteId]);
        $note = $st->fetch() ?: $note;
    }
    ?>
    <form method="post" class="card" id="note" data-busy="Сохраняю…">
      <?= csrf_field('note_save', ['id' => (int)$note['id']]) ?>
      <h2><?= $note['id'] ? 'Заметка «' . h($note['title']) . '»' : 'Новая заметка' ?></h2>
      <p class="hint">Текст прямо здесь — например, справка по банку или ответ на частый вопрос. Можно править в любой момент, бот сразу видит изменения. Заголовки «# …» делят длинную заметку на части.</p>
      <div class="grid">
        <label>Раздел<input name="section" list="secs" required value="<?= h($note['section']) ?>" placeholder="cards/mbank"></label>
        <label>Название<input name="title" required value="<?= h($note['title']) ?>"></label>
      </div>
      <label>Текст<textarea name="text" rows="12" style="font-family:inherit" required><?= h($note['body'] ?? '') ?></textarea></label>
      <label>Доверие<select name="trust"><option value="main">Проверенный</option><option value="aux" <?= ($note['trust'] ?? '') === 'aux' ? 'selected' : '' ?>>Вспомогательный</option></select></label>
      <button>Сохранить</button><?php if ($note['id']): ?> <a href="?tab=docs#note">отмена</a><?php endif; ?>
    </form>
    <form method="post" enctype="multipart/form-data" class="card" data-busy="Индексирую… не закрывайте страницу">
      <?= csrf_field('upload') ?>
      <h2>Загрузить материал</h2>
      <p class="hint">PDF, Word, TXT/Markdown, HTML, JSON (вопрос-ответ), Excel/CSV, ZIP. Лимит: <?= h(upload_limit_text()) ?>.</p>
      <div class="grid">
        <label>Раздел<input name="section" list="secs" required placeholder="visa/general"><datalist id="secs"><?php foreach ($known as $s): ?><option value="<?= h($s) ?>"><?php endforeach; ?></datalist></label>
        <label>Название<input name="title" placeholder="Как бот будет называть источник"></label>
      </div>
      <label>Файл<input type="file" name="file" accept=".<?= implode(',.', SUPPORTED_EXT) ?>" required></label>
      <label>Доверие<select name="trust"><option value="main">Проверенный — база компании, регламенты</option><option value="aux">Вспомогательный — черновики, ответы нейросетей</option></select></label>
      <button>Загрузить</button>
    </form>
    <div class="card">
      <h2>Материалы (<?= count($docs) ?>)</h2>
      <?php if (!$docs): ?><p class="hint">Пока пусто.</p><?php else: ?>
      <table>
        <tr><th>Раздел</th><th>Название</th><th>Фрагм.</th><th>Доверие</th><th>Добавлен</th><th></th></tr>
        <?php foreach ($docs as $d): ?>
          <tr class="<?= $d['active'] ? '' : 'off' ?>">
            <td><form method="post" style="display:flex;gap:4px"><?= csrf_field('doc_section', ['id' => $d['id']]) ?><input name="section" value="<?= h($d['section']) ?>" list="secs" style="width:140px;padding:4px 6px"><button class="sec" style="margin:0;padding:3px 8px">✓</button></form></td>
            <td><?= $d['format'] === 'note' ? '<a href="?tab=docs&note=' . (int)$d['id'] . '#note">' . h($d['title']) . '</a> <small class="muted">заметка</small>' : h($d['title']) . ' <small class="muted">' . h(strtoupper($d['format'])) . '</small>' ?></td><td><?= (int)$d['chunks'] ?></td>
            <td><?= $d['trust'] === 'aux' ? 'вспомог.' : 'проверен.' ?></td><td class="nw"><?= h(fmt_dt($d['created_at'], 'd.m.Y')) ?></td>
            <td class="act">
              <form method="post"><?= csrf_field('doc_toggle', ['id' => $d['id']]) ?><button class="sec"><?= $d['active'] ? 'Выкл' : 'Вкл' ?></button></form>
              <form method="post"><?= csrf_field('doc_trust', ['id' => $d['id']]) ?><button class="sec">Доверие</button></form>
              <form method="post" onsubmit="return confirm('Удалить материал?')"><?= csrf_field('doc_delete', ['id' => $d['id']]) ?><button class="danger">✕</button></form>
            </td></tr>
        <?php endforeach; ?>
      </table><?php endif; ?>
    </div>
    <form method="post" class="card"><?= csrf_field('kb_test') ?>
      <h2>Проверить поиск</h2>
      <div class="grid"><label>Вопрос<input name="q" value="<?= h($view['kb_q'] ?? '') ?>" required></label>
        <label>Разделы через запятую<input name="sections" value="<?= h($view['kb_sections'] ?? 'visa') ?>"></label></div>
      <button>Найти</button>
      <?php if (isset($view['kb_res'])): ?>
        <p class="hint" style="margin-top:10px">Найдено: <?= count($view['kb_res']) ?></p>
        <?php foreach ($view['kb_res'] as $i => $c): ?><details><summary>[<?= $i + 1 ?>] <code><?= h($c['section']) ?></code> <?= h(chunk_label($c)) ?></summary><pre><?= h($c['text']) ?></pre></details><?php endforeach; ?>
      <?php endif; ?>
    </form>
    <?php
}

/* ------------------------------------------------------------------ */
/*  Настройки                                                          */
/* ------------------------------------------------------------------ */

function view_settings(array $view): void
{
    $sc = scenario_active();
    $smart = (int)(sc_setting($sc, 'hr.smart_entity_type_id') ?? 0);
    $hb = @filemtime(data_dir() . '/worker.heartbeat');
    ?>
    <form method="post" class="card"><?= csrf_field('settings_save') ?>
      <h2>Приветствие</h2>
      <p class="hint">Первое сообщение в веб-чате и по /start в Telegram. Оно сохраняется в диалог, и бот знает, что уже поздоровался.</p>
      <textarea name="welcome" rows="3" style="font-family:inherit"><?= h(setting('welcome')) ?></textarea>
      <h2 style="margin-top:12px">Кнопки-подсказки в веб-чате</h2>
      <p class="hint">По одной на строку. Показываются под приветствием.</p>
      <textarea name="suggestions" rows="4" style="font-family:inherit"><?= h(setting('suggestions')) ?></textarea>
      <button>Сохранить</button>
    </form>

    <div class="card">
      <h2>Состояние системы</h2>
      <ul class="list">
        <li>Модель: <code><?= h(cfg('chat_model', 'gpt-5-mini')) ?></code><?= cfg('openai_api_key', 'sk-...') === 'sk-...' ? ' — <b class="bad">ключ OpenAI не задан</b>' : '' ?></li>
        <li>Telegram: <?= cfg('telegram_token') ? 'бот @' . h(cfg('telegram_bot_username', '?')) : '<span class="bad">токен не задан</span>' ?> · уведомления менеджерам: <?= cfg('manager_chat_ids') ? count((array)cfg('manager_chat_ids')) . ' чат(ов)' : '<span class="muted">не настроены</span>' ?></li>
        <li>Воркер таймеров: <?= $hb && time() - $hb < 90 ? '<span class="good">работает</span>' : '<b class="bad">не запущен' . ($hb ? ' (последний раз ' . date('d.m H:i', $hb) . ')' : '') . '</b> — sudo systemctl start vb2-worker' ?></li>
        <li>Битрикс24: <?= b24_configured() ? h(b24_portal()) . ' · режим <b>' . h(cfg('bitrix_mode', 'dry')) . '</b>' . (cfg('bitrix_mode') !== 'live' ? ' (запросы не отправляются, только журнал)' : '') : '<span class="muted">вебхук не задан</span>' ?></li>
        <li>Часовой пояс: <?= h(tz_label()) ?></li>
      </ul>
    </div>

    <?php
    if (can('users')) view_b24x($view);
}

/** Настройки → Выгрузка для анализа: диалоги открытых линий и CRM портала за период. */
function view_b24x(array $view): void
{
    $tz = app_tz();
    $first = new DateTimeImmutable('first day of last month', $tz);
    $last = new DateTimeImmutable('last day of last month', $tz);
    $pipes = b24_deal_pipelines();
    $cat = setting('b24x_category');
    if ($cat === '' && !isset($_SESSION['b24x_cat_seen'])) foreach ($pipes as $id => $p) if (mb_stripos($p['name'], 'продаж') !== false) { $cat = (string)$id; break; }
    $_SESSION['b24x_cat_seen'] = 1;
    ?>
    <div class="card" id="b24x">
      <h2>Выгрузка для анализа (Битрикс24)</h2>
      <?php $db = b24db_configured(); $c = b24db_cfg(); ?>
      <p class="hint">Источник: <?= $db ? '<b>база данных Битрикса</b> (' . h($c['ssh_user'] . '@' . $c['ssh_host']) . ' → ' . h($c['db_name']) . ', только чтение, SSH-туннель открывается на время выгрузки)' : 'REST API через вебхук (база не настроена — config.php → b24_db)' ?>.</p>
      <p class="hint">Данные портала <?= h(b24_portal_x() ?: '—') ?>, а не бота: все диалоги открытых линий всех сотрудников за период, лиды, сделки, контакты, звонки.
        Только чтение. Период — до 6 месяцев. Сбор идёт в фоне<?= $db ? ' (из базы — обычно меньше минуты)' : ', с паузами между запросами, чтобы не нагружать портал: месяц с ~1500 диалогами — порядка 10–20 минут' ?>.
        Вкладку можно закрыть. Готовый файл хранится до скачивания (не дольше 3 часов) и после скачивания удаляется.</p>
      <?php $job = b24x_job_latest(); if ($job): view_b24x_job($job); endif; ?>
      <form method="post" class="b24x-form"><?= csrf_field('b24x_start', ['back' => 'tab=settings#b24x']) ?>
        <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:end">
          <label>С <input type="date" name="from" required value="<?= h(setting('b24x_from') ?: $first->format('Y-m-d')) ?>"></label>
          <label>По <input type="date" name="to" required value="<?= h(setting('b24x_to') ?: $last->format('Y-m-d')) ?>" max="<?= h((new DateTimeImmutable('now', $tz))->format('Y-m-d')) ?>"></label>
          <label>Воронка сделок
            <select name="category">
              <option value="">все воронки</option>
              <?php foreach ($pipes as $id => $p): ?><option value="<?= h($id) ?>"<?= $cat === (string)$id ? ' selected' : '' ?>><?= h($p['name']) ?></option><?php endforeach; ?>
            </select>
          </label>
        </div>
        <?php if ($db): ?>
          <label style="margin-top:8px">Пароль MySQL (<?= h($c['db_user']) ?>) <input type="password" name="dbpass" autocomplete="off" required style="max-width:260px"></label>
          <p class="hint">Не сохраняется: передаётся только процессу выгрузки и стирается.</p>
        <?php endif; ?>
        <?php if (!$pipes): ?><p class="hint">Воронки ещё не загружены — вкладка «Битрикс24» → «Загрузить с портала». Пока выгрузятся сделки всех воронок.</p><?php endif; ?>
        <label class="row" style="margin-top:8px"><input type="checkbox" name="nomask" value="1"> Без маскировки персональных данных (телефоны, почта, фамилии, номера карт видны полностью)</label>
        <label class="row"><input type="checkbox" name="system" value="1"> Со служебными сообщениями Битрикса (переводы между операторами, «диалог принят / закрыт» — по умолчанию исключены, они раздувают файл)</label>
        <p class="hint">По умолчанию в телефонах скрыты 3 цифры (7914***4567), в почте — середина имени (iv***v@mail.ru), фамилии клиентов — до первой буквы, у номеров карт видны 4 последние цифры. Время — <?= h(tz_label()) ?>.</p>
        <div style="display:flex;gap:8px;flex-wrap:wrap">
          <?php $busy = b24x_job_running() !== null; ?>
          <button name="kind" value="dialogs"<?= $busy ? ' disabled' : '' ?>>Диалоги (zip)</button>
          <button name="kind" value="crm"<?= $busy ? ' disabled' : '' ?>>CRM (xlsx)</button>
          <button name="kind" value="all"<?= $busy ? ' disabled' : '' ?>>Всё одним архивом</button>
        </div>
      </form>
      <form method="post" style="margin-top:10px;display:flex;gap:8px;align-items:end;flex-wrap:wrap"><?= csrf_field('b24x_check', ['back' => 'tab=settings#b24x']) ?>
        <?php if ($db): ?><label>Пароль MySQL <input type="password" name="dbpass" autocomplete="off" required style="max-width:220px"></label><?php endif; ?>
        <button><?= $db ? 'Проверить подключение к базе' : 'Проверить доступ к порталу' ?></button></form>
      <?php if (!empty($view['b24x_check'])): ?>
        <ul class="list" style="margin-top:8px">
          <?php foreach ($view['b24x_check'] as [$k, $v, $ok]): ?><li><b class="<?= $ok ? 'good' : 'bad' ?>"><?= h($k) ?>:</b> <?= h($v) ?></li><?php endforeach; ?>
        </ul>
      <?php endif; ?>
      <details style="margin-top:10px"<?= $db && !is_file(b24db_key_path()) ? ' open' : '' ?>><summary class="hint" style="display:inline;cursor:pointer">Подключение к базе (SSH-ключ)</summary>
        <?php $line = b24db_key_line(); ?>
        <?php if ($line === ''): ?>
          <p class="hint">Ключа ещё нет. Он создаётся один раз и хранится на сервере бота; на сервере Битрикса ограничивается только пробросом порта MySQL.</p>
          <form method="post"><?= csrf_field('b24db_key', ['back' => 'tab=settings#b24x']) ?><button>Создать SSH-ключ</button></form>
        <?php else: ?>
          <p class="hint">Строка для <code>~<?= h($c['ssh_user'] ?? 'vb2tunnel') ?>/.ssh/authorized_keys</code> на сервере Битрикса — ключ сможет только пробросить <?= h($c['db_host'] . ':' . $c['db_port']) ?>, без консоли и команд:</p>
          <textarea readonly rows="3" style="width:100%;font-family:monospace;font-size:12px" onclick="this.select()"><?= h($line) ?></textarea>
        <?php endif; ?>
      </details>
      <details style="margin-top:10px"><summary class="hint" style="display:inline;cursor:pointer">Что внутри</summary>
        <ul class="list">
          <li><b>Диалоги:</b> dialogs.jsonl (по строке на сессию: линия, канал, ответственный, лид/сделка/контакт, реплики с временем и автором — клиент, менеджер, бот, система), dialogs.txt для чтения, messages.csv.</li>
          <li><b>CRM:</b> листы «Лиды созданные», «Лиды закрытые» (успех и провал по дате закрытия), «Сделки созданные», «Сделки закрытые», «Сделки из лидов периода» (вкл. созданные позже), «Контакты созданные», «Звонки», «Диалоги» (сводка по сессиям), «Сводка».</li>
          <li>Связи: у лида — контакт и дата его создания, сделки из лида, сессии открытых линий, число звонков; у сделки — лид и «лид из другого периода»; флаги Битрикса «повторный» и «повторное обращение».</li>
          <li>Вебхук: <code>b24_export_webhook</code> в config.php (если не задан — основной). Нужны права crm, imopenlines, желательно user (имена сотрудников).</li>
        </ul>
      </details>
    </div>
    <script>
    document.querySelectorAll('.b24x-form').forEach(f => f.addEventListener('submit', () => {
      // после сбора полей формы, иначе потеряется kind
      setTimeout(() => f.querySelectorAll('button').forEach(b => b.disabled = true), 0);
    }));
    </script>
    <?php
}

const B24X_STATES = ['queued' => 'в очереди', 'running' => 'идёт', 'done' => 'готово', 'error' => 'ошибка', 'cancelled' => 'отменено'];

/** Блок последнего задания: ход, журнал шагов, скачивание / отмена. Пока идёт — обновляется сам. */
function view_b24x_job(array $j): void
{
    $p = $j['params'];
    $active = in_array($j['state'], ['queued', 'running'], true);
    $kinds = ['dialogs' => 'диалоги', 'crm' => 'CRM', 'all' => 'всё'];
    $dur = (int)(($j['finished'] ?? time()) - ($j['started'] ?? $j['created']));
    ?>
    <div class="b24x-job" data-id="<?= h($j['id']) ?>" data-active="<?= $active ? 1 : 0 ?>" style="border:1px solid var(--line);border-radius:10px;padding:10px 14px;margin:0 0 14px">
      <b><?= h($p['from']) ?> — <?= h($p['to']) ?></b> · <?= h($kinds[$p['kind']] ?? $p['kind']) ?><?= $p['mask'] ? '' : ' · <b class="bad">без маскировки</b>' ?> ·
      <span class="b24x-state <?= $j['state'] === 'done' ? 'good' : ($j['state'] === 'error' ? 'bad' : '') ?>"><?= h(B24X_STATES[$j['state']] ?? $j['state']) ?></span>
      · <span class="b24x-meta muted"><?= sprintf('%d:%02d', intdiv($dur, 60), $dur % 60) ?>, запросов: <?= (int)$j['requests'] ?></span>
      <pre class="b24x-log" style="white-space:pre-wrap;font-size:12px;margin:8px 0;max-height:220px;overflow:auto"><?= h(implode("\n", $j['log'] ?? [])) ?></pre>
      <p class="b24x-err err"<?= $j['error'] ? '' : ' hidden' ?>><?= h((string)$j['error']) ?></p>
      <div class="b24x-done"<?= $j['state'] === 'done' ? '' : ' hidden' ?>>
        <?php if ($j['state'] === 'done' && $j['file']): ?>
          <p class="hint">Диалогов: <?= (int)$j['counts']['dialogs'] ?> · лидов: <?= (int)$j['counts']['leads'] ?> · сделок: <?= (int)$j['counts']['deals'] ?> · контактов: <?= (int)$j['counts']['contacts'] ?> · звонков: <?= (int)$j['counts']['calls'] ?>
            <?php foreach ($j['warnings'] ?? [] as $w): ?><br><span class="bad"><?= h($w) ?></span><?php endforeach; ?></p>
          <a href="?b24x_download=<?= h($j['id']) ?>"><b>Скачать <?= h($j['file']['name']) ?></b> (<?= round($j['file']['size'] / 1048576, 1) ?> МБ)</a>
          <span class="hint">— после скачивания файл удалится с сервера</span>
        <?php endif; ?>
      </div>
      <?php if ($active): ?>
        <form method="post" style="margin-top:6px"><?= csrf_field('b24x_cancel', ['job' => $j['id'], 'back' => 'tab=settings#b24x']) ?><button>Отменить</button></form>
      <?php endif; ?>
    </div>
    <?php if ($active): ?>
    <script>
    (() => {
      const box = document.querySelector('.b24x-job[data-active="1"]');
      if (!box) return;
      const tick = async () => {
        try {
          const j = await (await fetch('?b24x_status=' + box.dataset.id, {cache: 'no-store'})).json();
          if (['done', 'error', 'cancelled', 'gone'].includes(j.state)) { location.reload(); return; }
          box.querySelector('.b24x-state').textContent = {queued: 'в очереди', running: 'идёт'}[j.state] || j.state;
          const sec = Math.floor(Date.now() / 1000) - (j.started || j.created);
          box.querySelector('.b24x-meta').textContent = Math.floor(sec / 60) + ':' + String(sec % 60).padStart(2, '0') + ', запросов: ' + j.requests
            + (j.ago > 60 ? ' · портал не отвечает ' + j.ago + ' с' + (j.last_method ? ' (' + j.last_method + ')' : '') : '');
          const log = box.querySelector('.b24x-log'); log.textContent = (j.log || []).join('\n'); log.scrollTop = log.scrollHeight;
        } catch (e) {}
        setTimeout(tick, 2000);
      };
      setTimeout(tick, 1500);
    })();
    </script>
    <?php endif;
}


/* ------------------------------------------------------------------ */
/*  Битрикс24: поля лида, справочник                                   */
/* ------------------------------------------------------------------ */

function view_bitrix(array $view): void
{
    $sc = scenario_active();
    $smart = (int)(sc_setting($sc, 'hr.smart_entity_type_id') ?? 0);
    $ent = isset(B24_ENTITIES[$_GET['ent'] ?? '']) ? (string)$_GET['ent'] : 'deal';
    $fields = b24_fields($ent);
    $pipes = b24_deal_pipelines();
    $flow = b24_flow();
    $at = setting('b24_fields_' . $ent . '_at') ?: setting('b24_lead_fields_at');
    $loaded = (bool)b24_fields('deal');
    // поле «Услуга» в сделке — варианты для выбора по направлению
    $svcCode = bot_field_target($sc, '@product', 'deal');
    if ($svcCode === '' || $svcCode === '-') $svcCode = bot_field_suggest('@product', b24_fields('deal'), [], 'deal');
    $svcItems = (b24_fields('deal')[$svcCode]['items'] ?? []);
    $stageOpts = function (string $sel, string $empty = '— не менять —') use ($pipes): string {
        $o = '<option value="">' . $empty . '</option>';
        foreach ($pipes as $cid => $p) {
            $o .= '<optgroup label="' . h($p['name']) . '">';
            foreach ($p['stages'] as $sid => $name) $o .= '<option value="' . h($sid) . '"' . ($sel === (string)$sid ? ' selected' : '') . '>' . h($name) . '</option>';
            $o .= '</optgroup>';
        }
        if ($sel !== '' && !array_filter($pipes, fn($p) => isset($p['stages'][$sel]))) $o .= '<option value="' . h($sel) . '" selected>' . h($sel) . '</option>';
        return $o;
    };
    $botStates = array_filter($sc['states'], fn($s, $k) => $k !== 'greeting' && !str_starts_with($k, 'jobs'), ARRAY_FILTER_USE_BOTH);
    ?>
    <div class="card">
      <h2>Битрикс24</h2>
      <p class="hint"><?= b24_configured() ? 'Портал: ' . h(b24_portal()) . ' · режим <b>' . h(cfg('bitrix_mode', 'dry')) . '</b>' . (cfg('bitrix_mode') !== 'live' ? ' — в CRM ничего не пишется, в журнале диалога видно, что ушло бы' : ' — пишется по-настоящему') : '<b class="bad">вебхук не задан в config.php</b>' ?></p>
      <form method="post" class="inline-btn" style="display:inline"><?= csrf_field('b24_fields_load') ?><button <?= b24_configured() ? '' : 'disabled' ?>><?= $loaded ? 'Обновить с портала' : 'Загрузить с портала' ?></button></form>
      <span class="hint"> поля лида, сделки, контакта и воронки сделок<?= $at ? ' · загружено ' . h(fmt_dt($at)) : '' ?></span>
      <form method="post" class="row-form" style="margin-top:14px"><?= csrf_field('b24_bot_user') ?>
        <label>Сотрудник «Бот» в Битрикс24 — ID<input name="bot_user" value="<?= b24_bot_user() ?: '' ?>" placeholder="напр. 25" style="width:110px"></label>
        <button>Сохранить</button>
      </form>
      <p class="hint" style="margin-top:8px">Бот ставится ответственным за лиды, сделки, контакты и элементы HR, которые создаёт. Пока ответственный — бот, бот ведёт клиента. Менеджер сменил ответственного на себя — бот замолкает (проверка раз в минуту), а сообщения клиента падают в ленту сделки. Вернули ответственным бота — бот продолжает. ID — число в адресе профиля сотрудника: <code>/company/personal/user/<b>25</b>/</code>.
        <?= b24_bot_user() ? '' : '<b class="bad">Не задан — ответственным станет владелец вебхука, и «забрал / вернул» работать не будет.</b>' ?></p>
    </div>

    <form method="post" class="card"><?= csrf_field('b24_flow_save') ?>
      <h2>Направления: что создаём в CRM</h2>
      <p class="hint"><b>Сделка</b>: создаётся, когда понятен продукт и известен контакт клиента (телефон, e-mail, Telegram) или диалог дошёл до счёта / передачи менеджеру. Контакт ищется по телефону и e-mail среди существующих, иначе создаётся; сделка с ним связывается. <b>Лид</b>: как раньше (вакансии — всегда лид).
        <?= $pipes ? '' : '<br><b class="bad">Сначала загрузите данные с портала — появятся воронки и стадии.</b>' ?></p>
      <?php foreach (FLOW_PRODUCTS as $prod => $title): $f = $flow[$prod] ?? []; $isDeal = ($f['entity'] ?? 'lead') === 'deal'; ?>
        <details class="card" style="margin:10px 0;padding:10px 14px" <?= $isDeal || in_array($prod, ['visa', 'cards', 'green_card'], true) ? 'open' : '' ?>>
          <summary><b><?= h($title) ?></b> <span class="muted">— <?= $isDeal ? 'сделка' . (isset($pipes[(string)($f['category'] ?? 0)]) ? ', воронка «' . h($pipes[(string)$f['category']]['name']) . '»' : '') : 'лид' ?></span></summary>
          <div class="grid" style="margin-top:10px">
            <label>Создавать<select name="flow[<?= $prod ?>][entity]"><option value="lead">лид</option><option value="deal" <?= $isDeal ? 'selected' : '' ?>>контакт + сделку</option></select></label>
            <label>Воронка сделок<select name="flow[<?= $prod ?>][category]"><?php foreach ($pipes as $cid => $p): ?><option value="<?= h($cid) ?>" <?= (string)($f['category'] ?? '0') === (string)$cid ? 'selected' : '' ?>><?= h($p['name']) ?></option><?php endforeach; ?><?php if (!$pipes): ?><option value="<?= (int)($f['category'] ?? 0) ?>"><?= (int)($f['category'] ?? 0) ?></option><?php endif; ?></select></label>
            <label>Стадия при создании<select name="flow[<?= $prod ?>][stage_new]"><?= $stageOpts((string)($f['stage_new'] ?? ''), '— первая стадия воронки —') ?></select></label>
            <label>«Услуга» в сделке<?php if ($svcItems): ?><select name="flow[<?= $prod ?>][service]"><option value="">— по названию направления —</option><?php foreach ($svcItems as $id => $lbl): ?><option value="<?= h($id) ?>" <?= (string)($f['service'] ?? '') === (string)$id ? 'selected' : '' ?>><?= h($lbl) ?></option><?php endforeach; ?></select>
              <?php else: ?><input name="flow[<?= $prod ?>][service]" value="<?= h($f['service'] ?? '') ?>" placeholder="сопоставьте «Продукт» с полем сделки ниже"><?php endif; ?></label>
            <label>Ответственный при создании (ID)<input name="flow[<?= $prod ?>][assigned]" value="<?= (int)($f['assigned'] ?? 0) ?: '' ?>" placeholder="пусто — бот"></label>
          </div>
          <p class="hint" style="margin:4px 0">Стадия сделки по этапам бота (пусто — не менять):</p>
          <table class="kv">
            <?php foreach ($botStates as $k => $st): ?>
              <tr><td><?= h($st['title'] ?? $k) ?><br><code><?= h($k) ?></code></td>
                <td><select name="flow[<?= $prod ?>][stages][<?= h($k) ?>]" style="margin:0"><?= $stageOpts((string)($f['stages'][$k] ?? '')) ?></select></td></tr>
            <?php endforeach; ?>
          </table>
        </details>
      <?php endforeach; ?>
      <button>Сохранить направления</button>
    </form>

    <?php
    $map = b24_map($ent);
    $botFields = bot_fields_for($ent);
    if ($ent !== 'contact') foreach ((array)($sc['slots'] ?? []) as $n => $def) {
        if (!isset($botFields[$n]) && !isset(BOT_FIELDS[$n]) && !preg_match(BOT_INTERNAL_SLOTS, $n) && !slot_is_hidden($sc, $n) && !in_array($def['type'] ?? '', ['counter', 'state_ref'], true)) $botFields[$n] = [$def['label'] ?? $n, 'Другое'];
    }
    $groups = [];
    foreach ($botFields as $n => [$label, $g]) $groups[$g][$n] = $label;
    $taken = array_values(array_filter($map, fn($v) => $v !== '' && $v !== '-'));
    $gaps = b24_required_gaps($sc, $ent);
    $defaults = b24_defaults($ent);
    $opt = function (string $sel) use ($fields, $ent): string {
        $o = $ent === 'contact' ? '<option value="-"' . ($sel === '-' || $sel === '' ? ' selected' : '') . '>— не передавать —</option>'
            : '<option value=""' . ($sel === '' ? ' selected' : '') . '>— в комментарий —</option><option value="-"' . ($sel === '-' ? ' selected' : '') . '>— не передавать —</option>';
        foreach (['Стандартные поля' => false, 'Пользовательские поля' => true] as $title => $custom) {
            $o .= '<optgroup label="' . $title . '">';
            foreach ($fields as $code => $f) if ($f['custom'] === $custom && empty($f['readonly'])) {
                $o .= '<option value="' . h($code) . '"' . ($sel === $code ? ' selected' : '') . '>' . h($f['title']) . ' · ' . h($code) . ' (' . h($f['type']) . ($f['multiple'] ? ', множ.' : '') . ($f['required'] ? ', обяз.' : '') . ')</option>';
            }
            $o .= '</optgroup>';
        }
        if ($sel !== '' && $sel !== '-' && !isset($fields[$sel])) $o .= '<option value="' . h($sel) . '" selected>' . h($sel) . ' (нет в загруженном списке)</option>';
        return $o;
    };
    ?>
    <nav class="chips" id="fields"><?php foreach (B24_ENTITIES as $k => $v): ?><a href="?tab=bitrix&ent=<?= $k ?>#fields" class="<?= $ent === $k ? 'on' : '' ?>">Поля: <?= h($v) ?></a><?php endforeach; ?></nav>
    <form method="post" class="card"><?= csrf_field('b24_map_save', ['entity' => $ent]) ?>
      <h2>Обязательные поля: <?= h(B24_ENTITIES[$ent]) ?></h2>
      <?php if (!$fields): ?><p class="hint">Загрузите данные с портала.</p>
      <?php elseif (!$gaps): ?><p class="hint">На портале нет обязательных полей для этой сущности.</p>
      <?php else: ?>
        <p class="hint">Поля, без которых Битрикс может не создать запись. Если бот их не заполняет — задайте значение по умолчанию.</p>
        <table class="kv">
          <?php foreach ($gaps as $code => $g): ?>
            <tr class="<?= $g['how'] === '' ? 'miss' : '' ?>"><td><?= h($g['title']) ?><br><code><?= h($code) ?></code></td>
              <td><?= $g['how'] !== '' && $g['how'] !== 'значение по умолчанию' ? '<span class="good">' . h($g['how']) . '</span>' : '' ?>
                <?php if (!in_array($code, B24_SYSTEM_FILLED[$ent] ?? [], true)): ?>
                  <?php if ($g['items']): ?><select name="def[<?= h($code) ?>]" style="margin:4px 0 0"><option value="">— значение по умолчанию —</option><?php foreach ($g['items'] as $id => $lbl): ?><option value="<?= h($id) ?>" <?= (string)($defaults[$code] ?? '') === (string)$id ? 'selected' : '' ?>><?= h($lbl) ?></option><?php endforeach; ?></select>
                  <?php else: ?><input name="def[<?= h($code) ?>]" value="<?= h($defaults[$code] ?? '') ?>" placeholder="значение по умолчанию" style="margin-top:4px"><?php endif; ?>
                  <?= $g['how'] === '' ? '<br><b class="bad">не заполняется — Битрикс может отказать</b>' : '' ?>
                <?php endif; ?></td></tr>
          <?php endforeach; ?>
        </table>
      <?php endif; ?>

      <h2 style="margin-top:16px">Поля бота → поля: <?= h(B24_ENTITIES[$ent]) ?></h2>
      <p class="hint">Списки Битрикса заполняются по совпадению текста (бот получает варианты списка и старается назвать точно); нет в списке — выбирается «Другой / Другая», если такой вариант есть, а исходное значение — в комментарий. <span style="background:#fff8e6;padding:0 4px">Подсвечено</span> — подобрано по названию, проверьте.</p>
      <table class="kv">
        <?php foreach ($groups as $g => $items): ?>
          <tr><td colspan="2" style="padding-top:14px;font-family:inherit;font-size:14px;color:#1d2330"><b><?= h($g) ?></b></td></tr>
          <?php foreach ($items as $n => $label):
            if (isset(BOT_FIELDS_FIXED[$n]) || ($ent === 'deal' && in_array($n, ['client_name', 'phone'], true))): ?>
              <tr><td><?= h($label) ?><br><code><?= h($n) ?></code></td><td class="muted"><?= $ent === 'deal' ? 'в контакт сделки' : h(BOT_FIELDS_FIXED[$n] ?? '') ?></td></tr>
            <?php continue; endif;
            $cur = bot_field_target($sc, $n, $ent);
            $sug = '';
            if (!array_key_exists($n, $map) && ($cur === '' || ($ent === 'contact' && $cur === '-')) && $fields) { $sug = bot_field_suggest($n, $fields, $taken, $ent); if ($sug !== '') $cur = $sug; }
            if ($cur !== '' && $cur !== '-') $taken[] = $cur;
          ?>
            <tr<?= $sug ? ' style="background:#fff8e6"' : '' ?>><td><?= h($label) ?><br><code><?= h($n) ?></code></td>
              <td><select name="map[<?= h($n) ?>]" style="margin:0"><?= $opt($cur) ?></select></td></tr>
          <?php endforeach; ?>
        <?php endforeach; ?>
      </table>
      <button>Сохранить</button>
    </form>

    <form method="post" class="card"><?= csrf_field('b24_reference') ?>
      <h2>Справочник Битрикс24</h2>
      <p class="hint">Покажет права вебхука, стадии лидов и воронки/стадии смарт-процесса <?= $smart ?: '?' ?> — чтобы вписать коды в сценарий (settings.hr). Ничего не меняет.</p>
      <button <?= b24_configured() ? '' : 'disabled' ?>>Запросить</button>
      <?php if ($r = $view['b24ref'] ?? null): ?>
        <?php foreach ($r['errors'] as $e): ?><p class="err"><?= h($e) ?></p><?php endforeach; ?>
        <p style="margin-top:12px"><b>Права вебхука:</b> <?= h(implode(', ', (array)$r['scope'])) ?: '—' ?></p>
        <?php if ($r['lead_statuses']): ?>
          <p><b>Стадии лидов</b> (STATUS_ID):</p>
          <table class="kv"><?php foreach ($r['lead_statuses'] as $s): ?><tr><td><?= h($s['id']) ?></td><td><?= h($s['name']) ?> <small class="muted"><?= h($s['semantics'] === 'F' ? 'провал' : ($s['semantics'] === 'S' ? 'успех' : '')) ?></small></td></tr><?php endforeach; ?></table>
        <?php endif; ?>
        <?php if ($r['smart']): ?><p style="margin-top:12px"><b>Смарт-процесс <?= $smart ?>:</b> <?= h($r['smart']['title'] ?? '') ?> <?= !empty($r['smart']['relations']) ? '' : '' ?></p><?php endif; ?>
        <?php foreach ($r['smart_categories'] as $c): ?>
          <p><b>Воронка «<?= h($c['name']) ?>»</b> — categoryId: <code><?= (int)$c['id'] ?></code><?= $c['default'] ? ' (по умолчанию)' : '' ?></p>
          <table class="kv"><?php foreach ($c['stages'] as $s): ?><tr><td><?= h($s['id']) ?></td><td><?= h($s['name']) ?></td></tr><?php endforeach; ?></table>
        <?php endforeach; ?>
      <?php endif; ?>
    </form>
    <?php
}

/* ------------------------------------------------------------------ */
/*  Пользователи                                                       */
/* ------------------------------------------------------------------ */

function view_users(array $me): void
{
    ?>
    <div class="card"><h2>Пользователи админки</h2>
      <table class="users">
        <tr><th>Логин</th><th>Имя</th><th>Роль</th><th>Активен</th><th>Новый пароль</th><th>Последний вход</th><th></th></tr>
        <?php foreach (list_users() as $u): $f = 'u' . $u['id']; ?>
          <tr class="<?= $u['active'] ? '' : 'off' ?>">
            <td><b><?= h($u['login']) ?></b><?= (int)$u['id'] === (int)$me['id'] ? ' <span class="hint">(вы)</span>' : '' ?></td>
            <td><input name="name" form="<?= $f ?>" value="<?= h($u['name']) ?>"></td>
            <td><select name="role" form="<?= $f ?>"><?php foreach (ROLES as $k => $v): ?><option value="<?= $k ?>"<?= $u['role'] === $k ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></td>
            <td><input type="checkbox" name="active" value="1" form="<?= $f ?>"<?= $u['active'] ? ' checked' : '' ?>></td>
            <td><input type="password" name="password" form="<?= $f ?>" autocomplete="new-password" minlength="8" placeholder="не менять"></td>
            <td class="nw"><?= h($u['last_login_at'] ? fmt_dt($u['last_login_at']) : '—') ?></td>
            <td class="act">
              <form method="post" id="<?= $f ?>"><?= csrf_field('user_save', ['id' => $u['id']]) ?><button>Сохранить</button></form>
              <?php if ((int)$u['id'] !== (int)$me['id']): ?><form method="post" onsubmit="return confirm('Удалить пользователя?')"><?= csrf_field('user_delete', ['id' => $u['id']]) ?><button class="danger">Удалить</button></form><?php endif; ?>
            </td></tr>
        <?php endforeach; ?>
      </table>
    </div>
    <form method="post" class="card narrow"><?= csrf_field('user_add') ?>
      <h2>Добавить пользователя</h2>
      <label>Логин<input name="login" autocomplete="off" autocapitalize="none" spellcheck="false" required></label>
      <label>Имя<input name="name"></label>
      <label>Пароль<input type="password" name="password" autocomplete="new-password" minlength="8" required></label>
      <label>Роль<select name="role"><?php foreach (ROLES as $k => $v): ?><option value="<?= $k ?>"<?= $k === 'manager' ? ' selected' : '' ?>><?= $v ?></option><?php endforeach; ?></select></label>
      <button>Добавить</button>
    </form>
    <?php
}

function view_me(array $me): void
{
    ?>
    <form method="post" class="card narrow"><?= csrf_field('my_password') ?>
      <input type="text" name="login" value="<?= h($me['login']) ?>" autocomplete="username" hidden>
      <h2>Сменить пароль</h2>
      <label>Текущий пароль<input type="password" name="old" autocomplete="current-password" required></label>
      <label>Новый пароль<input type="password" name="password" autocomplete="new-password" minlength="8" required></label>
      <label>Ещё раз<input type="password" name="password2" autocomplete="new-password" minlength="8" required></label>
      <button>Сменить</button>
    </form>
    <form method="post" class="card narrow" onsubmit="return confirm('Выйти на всех запомненных компьютерах?')"><?= csrf_field('my_forget') ?>
      <h2>Запомненные компьютеры</h2><button class="sec">Забыть все компьютеры</button>
    </form>
    <?php
}

/* ------------------------------------------------------------------ */
/*  Страницы-документы                                                 */
/* ------------------------------------------------------------------ */

function view_pages(): void
{
    $list = page_list();
    $edit = (string)($_GET['edit'] ?? '');
    $draft = $_SESSION['page_draft'] ?? null; unset($_SESSION['page_draft']);
    $host = 'https://' . ($_SERVER['HTTP_HOST'] ?? '');
    $p = null;
    if ($draft) $p = $draft;
    elseif ($edit !== '' && $edit !== '_new' && ($row = page_get($edit))) $p = ['slug' => $row['slug'], 'md' => $row['md'], 'published' => (bool)$row['published'], 'orig' => $row['slug']];
    $isNew = !$p || ($p['orig'] ?? '') === '';
    $p ??= ['slug' => '', 'md' => '', 'published' => true, 'orig' => ''];
    ?>
    <div class="card">
      <h2>Страницы</h2>
      <p class="hint">Документы для клиентов и партнёров — меморандумы, предложения, инструкции. Пишутся в Markdown, открываются по постоянной ссылке на телефоне и компьютере, скачиваются в PDF с датой скачивания. Поисковики их не индексируют.</p>
      <?php if ($list): ?>
      <table class="clients">
        <tr><th>Документ</th><th>Адрес</th><th>Обновлён</th><th></th></tr>
        <?php foreach ($list as $r): $url = page_url($r['slug']); ?>
          <tr class="<?= $r['published'] ? '' : 'off' ?>">
            <td><a href="?tab=pages&edit=<?= urlencode($r['slug']) ?>"><?= h($r['title'] ?: $r['slug']) ?></a><?= $r['published'] ? '' : ' <small class="bad">снят с публикации</small>' ?></td>
            <td><a href="<?= h($url) ?>" target="_blank"><?= h($_SERVER['HTTP_HOST'] ?? '') . h($url) ?></a></td>
            <td class="nw"><?= h(fmt_dt($r['updated_at'])) ?><?= $r['updated_by'] !== '' ? '<br><small class="muted">' . h($r['updated_by']) . '</small>' : '' ?></td>
            <td class="nw"><a href="<?= h($url . (str_contains($url, '?') ? '&' : '?') . 'pdf') ?>">PDF</a></td>
          </tr>
        <?php endforeach; ?>
      </table>
      <?php endif; ?>
      <?php if (!$isNew): ?><p><a href="?tab=pages">+ Новая страница</a></p><?php endif; ?>
    </div>

    <form method="post" class="card" id="pform">
      <?= csrf_field('page_save', ['orig' => $p['orig'] ?? '']) ?>
      <h2><?= $isNew ? 'Новая страница' : 'Редактирование' ?></h2>
      <div class="drop" id="drop">
        <b>Перетащите сюда .md-файл</b> или <label class="pick">выберите<input type="file" id="mdfile" accept=".md,.markdown,.txt,text/markdown,text/plain" hidden></label>
        <small><?= $isNew ? 'Текст подставится ниже, адрес — из имени файла.' : 'Текст заменит содержимое этой страницы — адрес останется прежним.' ?> Заголовок документа — первая строка «# …».</small>
      </div>
      <div class="grid">
        <label>Адрес страницы
          <div class="slug"><span><?= h($_SERVER['HTTP_HOST'] ?? '') ?>/doc/?</span><input name="slug" id="slug" value="<?= h($p['slug']) ?>" required pattern="[a-z0-9][a-z0-9_\-]{1,39}" placeholder="memo-partner" title="латиница, цифры, - и _"></div>
        </label>
        <label class="row" style="margin-top:28px"><input type="checkbox" name="published" value="1" <?= !empty($p['published']) ? 'checked' : '' ?>> Опубликована (открывается по ссылке)</label>
      </div>
      <label>Текст (Markdown)<textarea name="md" id="md" rows="22" required spellcheck="true"><?= h($p['md']) ?></textarea></label>
      <button>Сохранить</button>
      <?php if (!$isNew): ?> <a href="<?= h(page_url($p['orig'])) ?>" target="_blank">Открыть страницу ↗</a><?php endif; ?>
    </form>
    <?php if (!$isNew): ?>
      <form method="post" class="inline" onsubmit="return confirm('Удалить страницу? Ссылка перестанет открываться.')"><?= csrf_field('page_delete', ['slug' => $p['orig']]) ?><button class="danger">Удалить страницу</button></form>
    <?php endif; ?>
    <script>
    (() => {
      const drop = document.getElementById('drop'), md = document.getElementById('md'), slug = document.getElementById('slug'), isNew = <?= $isNew ? 'true' : 'false' ?>;
      const tr = {а:'a',б:'b',в:'v',г:'g',д:'d',е:'e',ё:'e',ж:'zh',з:'z',и:'i',й:'y',к:'k',л:'l',м:'m',н:'n',о:'o',п:'p',р:'r',с:'s',т:'t',у:'u',ф:'f',х:'h',ц:'c',ч:'ch',ш:'sh',щ:'sch',ъ:'',ы:'y',ь:'',э:'e',ю:'yu',я:'ya'};
      const toSlug = s => s.toLowerCase().replace(/\.(md|markdown|txt)$/, '').split('').map(c => tr[c] ?? c).join('').replace(/[^a-z0-9_-]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 40);
      const load = f => {
        if (!f) return;
        if (!/\.(md|markdown|txt)$/i.test(f.name)) { alert('Нужен файл .md'); return; }
        const r = new FileReader();
        r.onload = () => {
          if (!isNew && md.value.trim() && !confirm('Заменить текст страницы содержимым «' + f.name + '»?')) return;
          md.value = r.result;
          if (isNew && !slug.value) slug.value = toSlug(f.name);
          drop.classList.add('ok'); drop.querySelector('b').textContent = '✓ ' + f.name + ' — проверьте и нажмите «Сохранить»';
          (slug.value ? md : slug).focus();
        };
        r.readAsText(f, 'utf-8');
      };
      ['dragenter', 'dragover'].forEach(ev => document.addEventListener(ev, e => { e.preventDefault(); drop.classList.add('over'); }));
      ['dragleave', 'drop'].forEach(ev => document.addEventListener(ev, e => { e.preventDefault(); if (ev === 'drop' || !e.relatedTarget) drop.classList.remove('over'); }));
      document.addEventListener('drop', e => load(e.dataTransfer.files[0]));
      document.getElementById('mdfile').addEventListener('change', e => load(e.target.files[0]));
    })();
    </script>
    <?php
}
