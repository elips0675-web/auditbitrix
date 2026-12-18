#!/usr/bin/env node
/**
 * Живая проверка report-editor.html в Chrome/Edge по file:// (Node.js 22+).
 *
 *   node tools/bitrix/tests/editor-browser.mjs
 *
 * Скрипт собирает report-editor.html во временный каталог по эталонному
 * снимку, открывает его в headless-браузере через DevTools Protocol и
 * проверяет: выбор статуса, комментарий, черновик localStorage, перезагрузку,
 * скачивание statuses.json и editor-draft.json, импорт плоской карты и
 * черновика, копирование находки и команды, сброс и отсутствие ошибок консоли.
 *
 * В scripts/gate.bat не входит: нужны Node.js 22+ и установленный Chrome или
 * Edge. Браузер и PHP можно задать через ELV_CHROME и ELV_PHP.
 */

import { spawn, spawnSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';
import { fileURLToPath, pathToFileURL } from 'node:url';

const scriptDir = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(scriptDir, '..', '..', '..');

function findChrome() {
    const candidates = [
        process.env.ELV_CHROME,
        'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
        'C:\\Program Files\\Microsoft\\Edge\\Application\\msedge.exe',
        'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe',
        '/usr/bin/google-chrome',
        '/usr/bin/chromium',
        '/usr/bin/chromium-browser',
        '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    ].filter(Boolean);
    for (const candidate of candidates) {
        if (fs.existsSync(candidate)) {
            return candidate;
        }
    }
    return null;
}

function findPhp() {
    const candidates = [
        process.env.ELV_PHP,
        'C:\\laragon\\bin\\php\\php-8.3.30-Win32-vs16-x64\\php.exe',
        'C:\\laragon\\bin\\php\\php-8.4.28-Win32-vs17-x64\\php.exe',
        'php',
    ].filter(Boolean);
    for (const candidate of candidates) {
        if (candidate === 'php' || fs.existsSync(candidate)) {
            const probe = spawnSync(candidate, ['-v'], { encoding: 'utf8' });
            if (probe.status === 0) {
                return candidate;
            }
        }
    }
    return null;
}

const chrome = findChrome();
const php = findPhp();
if (!chrome) {
    console.error('Не найден Chrome/Edge: задайте ELV_CHROME или установите браузер.');
    process.exit(2);
}
if (!php) {
    console.error('Не найден PHP: задайте ELV_PHP.');
    process.exit(2);
}
if (typeof WebSocket === 'undefined') {
    console.error('Нужен Node.js 22+ (глобальный WebSocket).');
    process.exit(2);
}

const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'elv-editor-browser-'));
const profileDir = path.join(tmp, 'profile');
const dlDir = path.join(tmp, 'downloads');
const editorPath = path.join(tmp, 'report-editor.html');
fs.mkdirSync(profileDir, { recursive: true });
fs.mkdirSync(dlDir, { recursive: true });

let failed = 0;
let total = 0;
function check(label, ok, detail = '') {
    total++;
    if (!ok) {
        failed++;
    }
    console.log(`${ok ? 'OK  ' : 'FAIL'} ${label}${detail !== '' ? ' — ' + detail : ''}`);
}

async function waitForFile(filePath, timeoutMs = 10000) {
    const started = Date.now();
    while (Date.now() - started < timeoutMs) {
        if (fs.existsSync(filePath) && !fs.existsSync(filePath + '.crdownload')) {
            return true;
        }
        await delay(100);
    }
    return false;
}

class Cdp {
    constructor(ws) {
        this.ws = ws;
        this.seq = 0;
        this.pending = new Map();
        this.listeners = new Map();
        this.events = [];
        ws.addEventListener('message', (event) => {
            const message = JSON.parse(String(event.data));
            if (message.id) {
                const pending = this.pending.get(message.id);
                if (!pending) {
                    return;
                }
                this.pending.delete(message.id);
                if (message.error) {
                    pending.reject(new Error(`${message.error.message} (${message.error.code})`));
                } else {
                    pending.resolve(message.result ?? {});
                }
                return;
            }
            if (!message.method) {
                return;
            }
            this.events.push(message);
            const key = `${message.sessionId || ''}|${message.method}`;
            for (const listener of [...(this.listeners.get(key) || [])]) {
                listener(message.params ?? {});
            }
            for (const listener of [...(this.listeners.get('*|' + message.method) || [])]) {
                listener(message.params ?? {});
            }
        });
    }

    send(method, params = {}, sessionId = undefined) {
        const id = ++this.seq;
        const payload = { id, method, params };
        if (sessionId) {
            payload.sessionId = sessionId;
        }
        return new Promise((resolve, reject) => {
            this.pending.set(id, { resolve, reject });
            this.ws.send(JSON.stringify(payload));
        });
    }

    once(method, sessionId = undefined, timeoutMs = 10000) {
        const key = `${sessionId || ''}|${method}`;
        return new Promise((resolve, reject) => {
            const timer = setTimeout(() => {
                this.off(key, handler);
                reject(new Error('таймаут ожидания события ' + method));
            }, timeoutMs);
            const handler = (params) => {
                clearTimeout(timer);
                this.off(key, handler);
                resolve(params);
            };
            this.on(key, handler);
        });
    }

    on(key, handler) {
        if (!this.listeners.has(key)) {
            this.listeners.set(key, []);
        }
        this.listeners.get(key).push(handler);
    }

    off(key, handler) {
        const list = this.listeners.get(key) || [];
        this.listeners.set(key, list.filter((item) => item !== handler));
    }
}

const browserErrors = [];
let child = null;
let ws = null;

async function main() {
    const build = spawnSync(php, [
        '-d', 'short_open_tag=1',
        path.join(root, 'tools', 'bitrix', 'make-report.php'),
        '--snapshot=' + path.join(root, 'snapshot-2026-12-15', 'bitrix-snapshot'),
        '--html=' + path.join(tmp, 'report.html'),
        '--json=' + path.join(tmp, 'findings.json'),
        '--quiet',
    ], { encoding: 'utf8' });
    if (build.status !== 0 || !fs.existsSync(editorPath)) {
        throw new Error('make-report.php не собрал редактор: ' + (build.stderr || build.stdout || '').trim());
    }

    child = spawn(chrome, [
        '--headless=new',
        '--disable-gpu',
        '--no-first-run',
        '--no-default-browser-check',
        '--disable-extensions',
        '--disable-background-networking',
        '--remote-debugging-port=0',
        '--user-data-dir=' + profileDir,
        'about:blank',
    ], { stdio: ['ignore', 'ignore', 'pipe'] });
    let stderr = '';
    child.stderr.on('data', (chunk) => { stderr += String(chunk); });

    const portFile = path.join(profileDir, 'DevToolsActivePort');
    let portText = '';
    const portStarted = Date.now();
    while (Date.now() - portStarted < 20000) {
        if (fs.existsSync(portFile)) {
            portText = fs.readFileSync(portFile, 'utf8').trim();
            if (portText.includes('\n')) {
                break;
            }
        }
        if (child.exitCode !== null) {
            throw new Error('браузер завершился до старта CDP: ' + stderr.trim());
        }
        await delay(100);
    }
    if (!portText) {
        throw new Error('CDP не поднялся: ' + stderr.trim());
    }
    const [port, wsPath] = portText.split(/\r?\n/);
    ws = new WebSocket(`ws://127.0.0.1:${port}${wsPath}`);
    await new Promise((resolve, reject) => {
        ws.addEventListener('open', resolve, { once: true });
        ws.addEventListener('error', () => reject(new Error('WebSocket CDP не открылся')), { once: true });
    });
    const cdp = new Cdp(ws);

    await cdp.send('Browser.setDownloadBehavior', {
        behavior: 'allow',
        downloadPath: dlDir,
        eventsEnabled: true,
    });
    try {
        await cdp.send('Browser.grantPermissions', {
            permissions: ['clipboardReadWrite', 'clipboardSanitizedWrite'],
            origin: 'file://',
        });
    } catch (e) {
        // file:// может не принимать origin в grantPermissions — проверим буфер
        // обмена через обратную связь кнопки и попытку чтения.
    }

    const { targetId } = await cdp.send('Target.createTarget', { url: 'about:blank' });
    const { sessionId } = await cdp.send('Target.attachToTarget', { targetId, flatten: true });
    await cdp.send('Page.enable', {}, sessionId);
    await cdp.send('Runtime.enable', {}, sessionId);
    await cdp.send('Log.enable', {}, sessionId);
    await cdp.send('DOM.enable', {}, sessionId);

    cdp.on('*|Runtime.exceptionThrown', (params) => {
        browserErrors.push('exception: ' + (params.exceptionDetails?.exception?.description || params.exceptionDetails?.text || 'unknown'));
    });
    cdp.on('*|Runtime.consoleAPICalled', (params) => {
        if (params.type === 'error') {
            browserErrors.push('console.error: ' + (params.args || []).map((arg) => arg.value ?? arg.description ?? '').join(' '));
        }
    });
    cdp.on('*|Log.entryAdded', (params) => {
        if (params.entry?.level === 'error') {
            browserErrors.push('log: ' + (params.entry.text || ''));
        }
    });

    async function evaluate(expression, { userGesture = true } = {}) {
        const result = await cdp.send('Runtime.evaluate', {
            expression,
            awaitPromise: true,
            returnByValue: true,
            userGesture,
        }, sessionId);
        if (result.exceptionDetails) {
            throw new Error('JS: ' + (result.exceptionDetails.exception?.description || result.exceptionDetails.text || 'exception'));
        }
        return result.result?.value;
    }

    async function waitFor(expression, timeoutMs = 5000) {
        const started = Date.now();
        let last;
        while (Date.now() - started < timeoutMs) {
            last = await evaluate(expression, { userGesture: false });
            if (last) {
                return last;
            }
            await delay(100);
        }
        return last;
    }

    async function navigateAndWait(url) {
        const loaded = cdp.once('Page.loadEventFired', sessionId, 15000);
        await cdp.send('Page.navigate', { url }, sessionId);
        await loaded;
        await waitFor('document.readyState === "complete" && !!document.querySelector("#tbl tbody tr")');
    }

    async function setImportFile(filePath) {
        const { root: docRoot } = await cdp.send('DOM.getDocument', { depth: 0 }, sessionId);
        const { nodeId } = await cdp.send('DOM.querySelector', { nodeId: docRoot.nodeId, selector: '#import' }, sessionId);
        await cdp.send('DOM.setFileInputFiles', { nodeId, files: [filePath] }, sessionId);
        await delay(100);
        await evaluate('(function(){var el=document.getElementById("import");if(el && el.files && el.files.length){el.dispatchEvent(new Event("change",{bubbles:true}));}})()');
    }

    async function setImportText(name, content) {
        const filePath = path.join(tmp, name);
        fs.writeFileSync(filePath, content, 'utf8');
        await setImportFile(filePath);
    }

    const fileUrl = pathToFileURL(editorPath).href + '?run=' + Date.now();
    await navigateAndWait(fileUrl);

    const data = await evaluate('JSON.parse(document.getElementById("editor-data").textContent)', { userGesture: false });
    const ids = data.findings.map((f) => f.id);
    const firstId = ids[0];
    const secondId = ids[1];
    const thirdId = ids[2];
    const fourthId = ids[3];
    check('загрузка file://: встроенный JSON и таблица находок', ids.length > 0 && (await evaluate('document.querySelectorAll("#tbl tbody select").length')) === ids.length, 'находок ' + ids.length);
    check('ключ черновика встроен в отчёт', typeof data.storeKey === 'string' && data.storeKey.startsWith('elv-statuses-'), data.storeKey);

    const initialPreview = JSON.parse(await evaluate('document.getElementById("preview").textContent', { userGesture: false }));
    check('начальный предпросмотр: все находки open', ids.every((id) => initialPreview[id] === 'open'));

    await evaluate(`(function(){var s=document.querySelector('#tbl select[data-id="' + ${JSON.stringify(firstId)} + '"]');s.value='fixed';s.dispatchEvent(new Event('change',{bubbles:true}));})()`);
    const comment = 'Проверено в браузере';
    await evaluate(`(function(){var i=document.querySelector('#tbl input[data-id="' + ${JSON.stringify(firstId)} + '"]');i.value=${JSON.stringify(comment)};i.dispatchEvent(new Event('input',{bubbles:true}));})()`);
    const previewAfter = JSON.parse(await evaluate('document.getElementById("preview").textContent', { userGesture: false }));
    const savedDraft = JSON.parse(await evaluate(`localStorage.getItem(${JSON.stringify(data.storeKey)}) || 'null'`, { userGesture: false }));
    check('выбор статуса меняет предпросмотр', previewAfter[firstId] === 'fixed');
    check(
        'черновик сохраняется в localStorage под уникальным ключом',
        savedDraft && savedDraft.statuses?.[firstId] === 'fixed' && savedDraft.comments?.[firstId] === comment
    );

    const reloaded = cdp.once('Page.loadEventFired', sessionId, 15000);
    await cdp.send('Page.reload', {}, sessionId);
    await reloaded;
    await waitFor('document.readyState === "complete" && !!document.querySelector("#tbl tbody tr")');
    const restored = await evaluate(`(function(){return {status: document.querySelector('#tbl select[data-id="' + ${JSON.stringify(firstId)} + '"]').value, comment: document.querySelector('#tbl input[data-id="' + ${JSON.stringify(firstId)} + '"]').value};})()`, { userGesture: false });
    check('после перезагрузки статус и комментарий восстанавливаются из localStorage', restored.status === 'fixed' && restored.comment === comment);

    await evaluate('document.getElementById("export").click()');
    const statusesPath = path.join(dlDir, 'statuses.json');
    const statusesDownloaded = await waitForFile(statusesPath);
    let exported = null;
    try {
        exported = JSON.parse(fs.readFileSync(statusesPath, 'utf8'));
    } catch (e) {}
    const expectedStatuses = JSON.parse(await evaluate('document.getElementById("preview").textContent', { userGesture: false }));
    check('скачивание statuses.json: файл совпадает с предпросмотром', statusesDownloaded && JSON.stringify(exported) === JSON.stringify(expectedStatuses));

    await evaluate('document.getElementById("export-draft").click()');
    const draftPath = path.join(dlDir, 'editor-draft.json');
    const draftDownloaded = await waitForFile(draftPath);
    let exportedDraft = null;
    try {
        exportedDraft = JSON.parse(fs.readFileSync(draftPath, 'utf8'));
    } catch (e) {}
    check(
        'скачивание editor-draft.json: статусы и комментарии вместе',
        draftDownloaded && exportedDraft?.statuses?.[firstId] === 'fixed' && exportedDraft?.comments?.[firstId] === comment
    );

    await setImportText('import-flat.json', JSON.stringify({
        [secondId]: 'accepted',
        [thirdId]: 'fixed',
        'unknown.finding': 'fixed',
        [fourthId]: 'bogus',
    }));
    const flatNote = await waitFor('document.getElementById("io-note").textContent');
    const flatPreview = JSON.parse(await evaluate('document.getElementById("preview").textContent', { userGesture: false }));
    const secondSelect = await evaluate(`document.querySelector('#tbl select[data-id="' + ${JSON.stringify(secondId)} + '"]').value`, { userGesture: false });
    check(
        'импорт statuses.json: известные id применяются, неизвестные и неверные статусы пропускаются',
        flatNote === 'Загружено статусов: 2, пропущено: 2'
            && flatPreview[secondId] === 'accepted'
            && flatPreview[thirdId] === 'fixed'
            && flatPreview[firstId] === 'fixed'
            && secondSelect === 'accepted'
            && !('unknown.finding' in flatPreview),
        String(flatNote)
    );

    await setImportText('import-draft.json', JSON.stringify({
        statuses: { [secondId]: 'fixed' },
        comments: { [secondId]: 'Комментарий из файла', 'unknown.id': 'игнор' },
    }));
    const draftNote = await waitFor('document.getElementById("io-note").textContent === "Загружено статусов: 1, комментариев: 1, пропущено: 1" ? document.getElementById("io-note").textContent : ""');
    const secondComment = await evaluate(`document.querySelector('#tbl input[data-id="' + ${JSON.stringify(secondId)} + '"]').value`, { userGesture: false });
    const secondPreview = JSON.parse(await evaluate('document.getElementById("preview").textContent', { userGesture: false }));
    check(
        'импорт editor-draft.json: статусы и комментарии применяются вместе',
        draftNote === 'Загружено статусов: 1, комментариев: 1, пропущено: 1'
            && secondComment === 'Комментарий из файла'
            && secondPreview[secondId] === 'fixed',
        String(draftNote)
    );

    await setImportText('import-bad.json', '{не json');
    const badNote = await waitFor('document.getElementById("io-note").textContent === "Не удалось прочитать JSON" || document.getElementById("io-note").textContent.indexOf("Не удалось прочитать JSON") === 0 ? document.getElementById("io-note").textContent : ""');
    check('битый JSON при импорте не меняет черновик и объясняет ошибку', badNote.startsWith('Не удалось прочитать JSON'), String(badNote));

    await evaluate(`(function(){var b=document.querySelector('#tbl button[data-copy="' + ${JSON.stringify(firstId)} + '"]');if(b){b.click();}})()`);
    const copyNote = await waitFor('(document.getElementById("io-note").textContent || "").indexOf("скопирована в буфер") !== -1 ? document.getElementById("io-note").textContent : ""');
    let clipboardFinding = '';
    try {
        clipboardFinding = await evaluate('navigator.clipboard.readText()', { userGesture: true });
    } catch (e) {}
    let clipOk = false;
    let clipPayload = null;
    try {
        clipPayload = JSON.parse(clipboardFinding);
        clipOk = clipPayload.id === firstId && clipPayload.status === 'fixed' && clipPayload.comment === comment;
    } catch (e) {}
    check('копирование находки: JSON с id, статусом и комментарием', copyNote !== '' && (clipboardFinding === '' || clipOk), clipboardFinding === '' ? 'буфер не читается, проверена обратная связь' : 'буфер содержит JSON находки');

    await evaluate('document.getElementById("copy-command").click()');
    const commandNote = await waitFor('document.getElementById("io-note").textContent === "Команда скопирована" ? document.getElementById("io-note").textContent : ""');
    let clipboardCommand = '';
    try {
        clipboardCommand = await evaluate('navigator.clipboard.readText()', { userGesture: true });
    } catch (e) {}
    check(
        'копирование команды пересборки',
        commandNote === 'Команда скопирована' && (clipboardCommand === '' || clipboardCommand === data.command),
        clipboardCommand === '' ? 'буфер не читается, проверена обратная связь' : 'буфер содержит команду'
    );

    const findingsList = Array.isArray(data.findings) ? data.findings : [];
    const manual = Array.isArray(data.manual) ? data.manual : [];
    const mFirst = manual[0] || null;
    const byIdData = {};
    findingsList.forEach((f) => { byIdData[f.id] = f; });
    async function visibleFindingIds() {
        return evaluate('Array.from(document.querySelectorAll("#tbl tbody tr[data-row-id]")).filter(function(tr){return tr.style.display !== "none";}).map(function(tr){return tr.getAttribute("data-row-id");})', { userGesture: false });
    }

    const manualTarget = mFirst ? (mFirst.status === 'pass' ? 'not_checked' : 'pass') : '';
    if (mFirst) {
        await evaluate(`(function(){var s=document.querySelector('#manual-tbl select[data-manual-id="' + ${JSON.stringify(mFirst.id)} + '"]');s.value=${JSON.stringify(manualTarget)};s.dispatchEvent(new Event('change',{bubbles:true}));})()`);
    }
    const manualAfter = await evaluate(`(function(){var s=document.querySelector('#manual-tbl select[data-manual-id="' + ${JSON.stringify(mFirst ? mFirst.id : '')} + '"]');var row=s?s.closest('tr'):null;return {exists:!!s,value:s?s.value:'',dirty:!!(row&&row.classList.contains('dirty')),progress:(document.getElementById('progress')||{}).textContent||''};})()`, { userGesture: false });
    const previewManual = JSON.parse(await evaluate('document.getElementById("preview").textContent', { userGesture: false }));
    const draftManual = JSON.parse(await evaluate(`localStorage.getItem(${JSON.stringify(data.storeKey)}) || 'null'`, { userGesture: false }));
    check(
        'ручной чек-лист: статус меняет предпросмотр, прогресс, dirty и черновик',
        !!mFirst && manual.length > 0
            && (await evaluate('document.querySelectorAll("#manual-tbl tbody tr").length', { userGesture: false })) === manual.length
            && (await evaluate('document.querySelectorAll("#manual-tbl select[data-manual-id]").length', { userGesture: false })) === manual.length
            && manualAfter.exists && manualAfter.value === manualTarget
            && manualAfter.dirty
            && manualAfter.progress === `Заполнено 1 из ${manual.length}`
            && previewManual[mFirst.id] === manualTarget
            && draftManual && draftManual.manual && draftManual.manual[mFirst.id] === manualTarget,
        manualAfter.progress
    );

    const manualReload = cdp.once('Page.loadEventFired', sessionId, 15000);
    await cdp.send('Page.reload', {}, sessionId);
    await manualReload;
    await waitFor('document.readyState === "complete" && !!document.querySelector("#tbl tbody tr") && !!document.querySelector("#manual-tbl tbody tr")');
    const manualAfterReload = await evaluate(`(function(){var s=document.querySelector('#manual-tbl select[data-manual-id="' + ${JSON.stringify(mFirst ? mFirst.id : '')} + '"]');return {value:s?s.value:'',progress:(document.getElementById('progress')||{}).textContent||''};})()`, { userGesture: false });
    check(
        'после перезагрузки статус ручного пункта и прогресс восстанавливаются',
        !!mFirst && manualAfterReload.value === manualTarget
            && manualAfterReload.progress === `Заполнено 1 из ${manual.length}`
    );

    let filterKey = '';
    let filterValue = '';
    for (const key of ['domain', 'severity', 'effortClass']) {
        const counts = {};
        findingsList.forEach((f) => {
            const v = String(f[key] ?? '');
            counts[v] = (counts[v] || 0) + 1;
        });
        const candidate = Object.keys(counts).find((v) => counts[v] > 0 && counts[v] < findingsList.length);
        if (candidate !== undefined) {
            filterKey = key;
            filterValue = candidate;
            break;
        }
    }
    const filterSelectId = filterKey === 'domain' ? 'filter-domain' : (filterKey === 'severity' ? 'filter-severity' : 'filter-effort');
    if (filterKey) {
        await evaluate(`(function(){var s=document.getElementById(${JSON.stringify(filterSelectId)});s.value=${JSON.stringify(filterValue)};s.dispatchEvent(new Event('change',{bubbles:true}));})()`);
    }
    const expectedFiltered = (filterKey ? findingsList.filter((f) => String(f[filterKey] ?? '') === filterValue) : findingsList).map((f) => f.id).sort();
    const actualFiltered = (await visibleFindingIds()).slice().sort();
    check(
        'фильтр по домену/критичности/трудозатратам скрывает несовпадающие находки',
        findingsList.length > 0 && JSON.stringify(actualFiltered) === JSON.stringify(expectedFiltered),
        filterKey ? `${filterKey}=${filterValue}: ${actualFiltered.length} из ${findingsList.length}` : 'все находки совпадают'
    );

    await evaluate('(function(){["filter-domain","filter-severity","filter-effort","filter-status"].forEach(function(id){var s=document.getElementById(id);if(s){s.value="";s.dispatchEvent(new Event("change",{bubbles:true}));}});})()');
    const sevRank = { critical: 0, warning: 1, info: 2 };
    const effortRank = { quick: 0, mid: 1, big: 2 };
    await evaluate('(function(){var s=document.getElementById("sort-by");s.value="effort";s.dispatchEvent(new Event("change",{bubbles:true}));})()');
    const effortOrder = (await visibleFindingIds()).map((id) => effortRank[byIdData[id] ? byIdData[id].effortClass : ''] ?? 9);
    let effortSorted = effortOrder.length > 0;
    for (let i = 1; i < effortOrder.length; i++) {
        if (effortOrder[i] < effortOrder[i - 1]) {
            effortSorted = false;
        }
    }
    await evaluate('(function(){var s=document.getElementById("sort-by");s.value="severity";s.dispatchEvent(new Event("change",{bubbles:true}));})()');
    const severityOrder = (await visibleFindingIds()).map((id) => sevRank[byIdData[id] ? byIdData[id].severity : ''] ?? 9);
    let severitySorted = severityOrder.length > 0;
    for (let i = 1; i < severityOrder.length; i++) {
        if (severityOrder[i] < severityOrder[i - 1]) {
            severitySorted = false;
        }
    }
    check(
        'сортировка по трудозатратам и критичности меняет порядок строк',
        effortSorted && severitySorted,
        'effort: ' + effortOrder.join('') + ', severity: ' + severityOrder.join('')
    );

    const previewBeforeBulk = JSON.parse(await evaluate('document.getElementById("preview").textContent', { userGesture: false }));
    await evaluate('(function(){var s=document.getElementById("filter-status");s.value="fixed";s.dispatchEvent(new Event("change",{bubbles:true}));})()');
    const visibleBeforeBulk = await visibleFindingIds();
    const expectedFixed = findingsList.filter((f) => previewBeforeBulk[f.id] === 'fixed').map((f) => f.id).sort();
    const visibleFixed = visibleBeforeBulk.slice().sort();
    const bulkVisibleCount = visibleBeforeBulk.length;
    await evaluate('(function(){var s=document.getElementById("bulk-status");s.value="accepted";document.getElementById("bulk-apply").click();})()');
    const bulkNote = await waitFor('document.getElementById("io-note").textContent === "Применено находок: ' + bulkVisibleCount + '" ? document.getElementById("io-note").textContent : ""');
    const previewAfterBulk = JSON.parse(await evaluate('document.getElementById("preview").textContent', { userGesture: false }));
    const visibleSet = new Set(visibleBeforeBulk);
    let bulkOnlyVisible = visibleBeforeBulk.length > 0;
    let bulkHiddenOk = true;
    Object.keys(byIdData).forEach((id) => {
        if (visibleSet.has(id)) {
            if (previewAfterBulk[id] !== 'accepted') {
                bulkOnlyVisible = false;
            }
        } else if (previewAfterBulk[id] !== previewBeforeBulk[id]) {
            bulkHiddenOk = false;
        }
    });
    const bulkDirty = await evaluate(`(function(){var tr=document.querySelector('#tbl tbody tr[data-row-id="' + ${JSON.stringify(visibleBeforeBulk[0] || '')} + '"]');return !!(tr && tr.classList.contains('dirty'));})()`, { userGesture: false });
    check(
        'фильтр по статусу и массовое действие меняют только видимые находки',
        JSON.stringify(visibleFixed) === JSON.stringify(expectedFixed)
            && bulkVisibleCount > 0 && bulkVisibleCount < findingsList.length
            && bulkNote === 'Применено находок: ' + bulkVisibleCount
            && bulkOnlyVisible && bulkHiddenOk && bulkDirty,
        'видимых ' + bulkVisibleCount + ' из ' + findingsList.length
    );

    await evaluate('(function(){["filter-domain","filter-severity","filter-effort","filter-status"].forEach(function(id){var s=document.getElementById(id);if(s){s.value="";s.dispatchEvent(new Event("change",{bubbles:true}));}});})()');
    await evaluate('document.getElementById("copy-link").click()');
    const linkNote = await waitFor('document.getElementById("io-note").textContent === "Ссылка скопирована" ? document.getElementById("io-note").textContent : ""');
    check('копирование ссылки на редактор: обратная связь', linkNote === 'Ссылка скопирована', String(linkNote));

    const csvPath = path.join(dlDir, 'editor-statuses.csv');
    await evaluate('document.getElementById("export-csv").click()');
    const csvDownloaded = await waitForFile(csvPath);
    let csvBuf = Buffer.alloc(0);
    let csvText = '';
    try {
        csvBuf = fs.readFileSync(csvPath);
        csvText = csvBuf.toString('utf8');
    } catch (e) {}
    const csvBody = csvText.replace(/^\uFEFF/, '');
    const csvLines = csvBody.split('\r\n');
    const csvHeader = 'section;id;severity;domain;title;effort;status;comment';
    const csvNote = await waitFor('(document.getElementById("io-note").textContent || "").indexOf("CSV сохранён") === 0 ? document.getElementById("io-note").textContent : ""');
    const finalPreview = JSON.parse(await evaluate('document.getElementById("preview").textContent', { userGesture: false }));
    const manualLine = csvLines.find((line) => line.startsWith('manual;' + (mFirst ? mFirst.id : '') + ';')) || '';
    const findingLine = csvLines.find((line) => line.startsWith('finding;' + firstId + ';')) || '';
    const csvBom = csvBuf.length >= 3 && csvBuf[0] === 0xEF && csvBuf[1] === 0xBB && csvBuf[2] === 0xBF;
    const manualStatusExpected = mFirst ? finalPreview[mFirst.id] : '';
    const csvManualOk = !!mFirst && manualLine !== '' && manualLine.endsWith(';' + manualStatusExpected + ';');
    const csvFindingOk = findingLine !== ''
        && findingLine.startsWith('finding;' + firstId + ';')
        && findingLine.endsWith(';' + finalPreview[firstId] + ';' + comment);
    check(
        'скачивание CSV: BOM, CRLF, заголовок, находки и ручные пункты',
        csvDownloaded && csvBuf.length > 3 && csvBom && csvText.includes('\r\n')
            && csvLines[0] === csvHeader
            && csvLines.length === findingsList.length + manual.length + 2
            && csvFindingOk && csvManualOk
            && csvNote === 'CSV сохранён: editor-statuses.csv',
        'строк ' + csvLines.length + ', note ' + csvNote
    );

    const resetReload = cdp.once('Page.loadEventFired', sessionId, 15000);
    await evaluate('document.getElementById("reset").click()');
    await resetReload;
    await waitFor('document.readyState === "complete" && !!document.querySelector("#tbl tbody tr")');
    const afterResetPreview = JSON.parse(await evaluate('document.getElementById("preview").textContent', { userGesture: false }));
    const afterResetStorage = await evaluate(`localStorage.getItem(${JSON.stringify(data.storeKey)})`, { userGesture: false });
    const afterResetComment = await evaluate(`document.querySelector('#tbl input[data-id="' + ${JSON.stringify(firstId)} + '"]').value`, { userGesture: false });
    check(
        'сброс черновика: localStorage очищен, статусы и комментарии вернулись к исходным',
        ids.every((id) => afterResetPreview[id] === 'open') && afterResetStorage === null && afterResetComment === ''
    );
    const afterResetManual = await evaluate(`(function(){var s=document.querySelector('#manual-tbl select[data-manual-id="' + ${JSON.stringify(mFirst ? mFirst.id : '')} + '"]');return {value:s?s.value:'',progress:(document.getElementById('progress')||{}).textContent||''};})()`, { userGesture: false });
    check(
        'сброс черновика: ручной чек-лист вернулся к исходным статусам',
        !!mFirst && afterResetManual.value === mFirst.status
            && afterResetManual.progress === `Заполнено 0 из ${manual.length}`
    );

    check('ошибок консоли и исключений в браузере нет', browserErrors.length === 0, browserErrors.join(' | '));
}

try {
    await main();
} catch (e) {
    check('выполнение браузерного сценария', false, e?.stack || String(e));
} finally {
    try {
        if (ws && ws.readyState === WebSocket.OPEN) {
            ws.close();
        }
    } catch (e) {}
    try {
        if (child && child.exitCode === null) {
            child.kill();
        }
    } catch (e) {}
    await delay(300);
    try {
        fs.rmSync(tmp, { recursive: true, force: true });
    } catch (e) {}
}

console.log('');
console.log(`Браузерная проверка редактора: проверок ${total}, провалов ${failed}.`);
process.exit(failed === 0 ? 0 : 1);
