window.mountV2BoardRisk = container => {
    if (!container) return;
    const recordsPanel = container.querySelector("[data-risk-records]");
    const rulesPanel = container.querySelector("[data-risk-rules]");
    if (!recordsPanel || !rulesPanel) return;
    // Static markup; API response values are rendered with textContent.
    if (!window.settings.risk_enabled) {
        const disabled = '<div class="alert alert-info m-3" role="status">订阅风控尚未启用。完成数据库迁移后，在 .env 设置 RISK_ENABLED=true，并刷新配置缓存。</div>';
        recordsPanel.innerHTML = rulesPanel.innerHTML = disabled;
        return;
    }

    recordsPanel.innerHTML = `
<div class="bg-white p-3">
    <form id="risk-filter" class="form-row align-items-center mb-3">
        <label class="col-sm mb-2"><span class="sr-only">邮箱</span><input class="ant-input" name="email" type="search" placeholder="邮箱"></label>
        <label class="col-sm mb-2"><span class="sr-only">客户 ID</span><input class="ant-input" name="user_id" type="number" min="1" placeholder="客户 ID"></label>
        <label class="col-sm mb-2"><span class="sr-only">IP</span><input class="ant-input" name="ip" type="search" placeholder="IP"></label>
        <label class="col-sm mb-2"><span class="sr-only">封禁来源</span><select class="form-control" name="source"><option value="">全部来源</option><option value="manual">手动</option><option value="auto">自动</option></select></label>
        <div class="col-sm-auto mb-2"><button class="ant-btn">查询</button> <button id="risk-new" type="button" class="ant-btn ant-btn-primary">新增封禁</button></div>
    </form>
    <p class="mb-2"><span id="risk-message" class="ant-tag" role="status">读取中…</span></p>
    <p id="risk-reputation" class="text-muted mb-3" role="status" hidden></p>
    <div class="v2board-table ant-table-wrapper">
        <div class="ant-table ant-table-small">
            <div class="ant-table-content table-responsive">
                <table class="w-100">
                    <thead class="ant-table-thead"><tr><th>目标</th><th>来源 / 原因</th><th>到期</th><th>状态</th><th>操作</th></tr></thead>
                    <tbody id="risk-bans" class="ant-table-tbody"></tbody>
                </table>
            </div>
        </div>
    </div>
    <div class="d-flex justify-content-end align-items-center mt-3">
        <button id="risk-prev" type="button" class="ant-btn ant-btn-sm mr-2" disabled>上一页</button>
        <span id="risk-page" class="text-muted mr-2"></span>
        <button id="risk-next" type="button" class="ant-btn ant-btn-sm" disabled>下一页</button>
    </div>
</div>
<dialog id="risk-ban-dialog" class="p-0 border-0 rounded shadow" hidden style="width:520px;max-width:calc(100vw - 32px)">
    <div class="ant-modal-content">
        <div class="ant-modal-header"><h3 class="ant-modal-title">新增封禁</h3></div>
        <form id="risk-ban">
            <div class="ant-modal-body">
                <label class="form-group d-block">类型<select class="form-control" name="type"><option value="token">客户订阅 Token</option><option value="ip">IP</option></select></label>
                <label class="form-group d-block" id="risk-ban-account">邮箱或客户 ID<input class="ant-input" name="account" maxlength="255"></label>
                <label class="form-group" id="risk-ban-ip">IP<input class="ant-input" name="ip"></label>
                <label class="form-group d-block">有效分钟<input class="ant-input" name="minutes" type="number" min="1" max="259200" value="60" required></label>
                <label class="form-group d-block">原因<input class="ant-input" name="reason" maxlength="255" required></label>
                <p id="risk-ban-error" class="text-danger mb-0" role="alert"></p>
            </div>
            <div class="ant-modal-footer"><button id="risk-cancel-ban" type="button" class="ant-btn">取消</button><button type="submit" class="ant-btn ant-btn-primary">确认封禁</button></div>
        </form>
    </div>
</dialog>`;

    const settingRow = (label, hint, control) => `
<div class="row mx-0 py-3 px-2 border-bottom align-items-center">
    <div class="col-lg-6">
        <div class="font-w600">${label}</div>
        <p class="text-muted font-size-sm mb-2 mb-lg-0">${hint}</p>
    </div>
    <div class="col-lg-6">${control}</div>
</div>`;
    const ruleGroup = (title, contents) => `
<section>
    <h3 class="font-size-sm font-w600 text-muted mb-0 px-2 pt-3">${title}</h3>
    ${contents}
</section>`;
    const uaSetting = (name, label, hint = '每行一条正则，输入完成后自动保存。') => settingRow(label, hint,
        `<textarea class="form-control" name="${name}" aria-label="${label}" rows="4" maxlength="8192"></textarea>`);
    rulesPanel.innerHTML = `
<form id="risk-rules">
    <fieldset disabled>
        ${settingRow('风控模式', '观察模式记录新请求的判定。执行模式累计请求分数并自动封禁。已有封禁持续生效，动态封禁按分数恢复。', '<select class="form-control" name="mode" aria-label="风控模式"><option value="observe">观察</option><option value="enforce">执行</option></select>')}
        ${ruleGroup('拦截规则', `
            ${uaSetting('block_only', '仅拦截 UA', '用于已停用的客户端。每行一条正则，优先于白名单。命中后跳过 IP 评分和 Token 计数。')}
            ${uaSetting('scan', '扫描器 UA')}
            ${uaSetting('browser', '浏览器 UA')}
            ${uaSetting('block', '额外拦截 UA')}
        `)}
        ${ruleGroup('白名单与豁免', `
            ${settingRow('仅允许白名单', '未命中其他规则时，要求命中 UA 白名单。', '<div class="custom-control custom-switch"><input class="custom-control-input" id="risk-allowlist-only" name="allowlist_only" type="checkbox"><label class="custom-control-label" for="risk-allowlist-only">启用</label></div>')}
            ${uaSetting('allow', 'UA 白名单')}
            ${uaSetting('allow_excluded', '白名单排除项')}
            ${settingRow('IP 特赦名单', '每行一个 IP。命中后跳过 IP 评分，仍执行 UA 规则、封禁检查和 Token 风控。', '<textarea class="form-control" name="ip_allow" aria-label="IP 特赦名单" rows="4" maxlength="16384"></textarea>')}
            ${uaSetting('idc_exempt', '机房扣分豁免 UA')}
        `)}
        ${ruleGroup('观察规则', uaSetting('observe', '额外观察 UA'))}
        ${settingRow('机房 IP 数据库', '来源为 ipinfo_lite.mmdb。', '<output id="risk-mmdb" aria-live="polite"></output>')}
    </fieldset>
    <p id="risk-rules-status" class="px-4 mt-3 mb-0" role="status">读取配置中…</p>
</form>
<form id="risk-test" class="px-4 pb-3">
    ${settingRow('测试已保存的规则', '用实际 UA 和 IP 查看归类、ASN 及基础分值。', '<input class="ant-input mb-2" name="user_agent" aria-label="User-Agent" maxlength="2048" placeholder="User-Agent"><input class="ant-input mb-2" name="ip" aria-label="客户端 IP" placeholder="客户端 IP（可选）"><button class="ant-btn">测试</button><output id="risk-test-result" class="d-block mt-2" aria-live="polite"></output>')}
</form>`;
    const byId = id => container.querySelector("#" + id);
    const message = byId("risk-message");
    const filter = byId("risk-filter");
    if (!filter) return;
    const ban = byId("risk-ban");
    const banDialog = byId("risk-ban-dialog");
    container.querySelector("[data-risk-overlay]").appendChild(banDialog);
    const banError = byId("risk-ban-error");
    const rules = byId("risk-rules");
    const rulesStatus = byId("risk-rules-status");
    const previous = byId("risk-prev");
    const next = byId("risk-next");
    let page = 1;
    let loadId = 0;
    let rulesLoaded = false;
    let saveTimer;
    let saveVersion = 0;
    let saveQueue = Promise.resolve();
    const auth = () => window.localStorage.getItem("authorization");

    async function request(action, data) {
        const isGet = action.startsWith("fetch?");
        const base = window.settings.host || location.origin;
        const prefix = window.settings.secure_path.replace(/^\/+|\/+$/g, "");
        const response = await fetch(base.replace(/\/$/, "") + "/api/v1/" + prefix + "/risk/" + action, {
            method: isGet ? "GET" : "POST",
            headers: { Accept: "application/json", "Content-Type": "application/json", Authorization: auth() || "" },
            body: isGet ? undefined : JSON.stringify(data),
        });
        const result = await response.json();
        if (!response.ok) throw new Error(result.message || "风控请求失败");
        return result.data;
    }

    function showMode(mode) {
        message.textContent = mode === "enforce" ? "执行模式" : "观察模式";
        message.className = mode === "enforce" ? "ant-tag ant-tag-green" : "ant-tag ant-tag-blue";
    }

    const timestamp = seconds => seconds ? new Date(seconds * 1000).toLocaleString() : "—";
    const classes = { scan: "扫描器", browser: "浏览器", normal: "非白名单" };
    const reputationStates = { trusted: "IP 特赦", banned: "封禁中", low_score: "低分拦截", normal: "正常" };
    const mmdbStates = { readable: "文件可读", reader_missing: "PHP Reader 缺失", file_unreadable: "文件不存在或不可读" };

    async function load() {
        const id = ++loadId;
        const params = new URLSearchParams(new FormData(filter));
        params.set("page", page);
        const data = await request("fetch?" + params);
        if (id !== loadId) return;
        if (page > data.bans.last_page) {
            page = data.bans.last_page;
            return load();
        }
        showMode(data.rules.mode);
        const reputation = byId("risk-reputation");
        const ipState = data.reputation;
        reputation.hidden = !ipState;
        reputation.textContent = ipState ? [
            ipState.ip, ipState.score + " 分", reputationStates[ipState.status],
            "最近违规 " + timestamp(ipState.last_violation_at),
            "最近扣分原因 " + (ipState.last_reason || "—"),
            "下次恢复 " + timestamp(ipState.next_recovery_at)
        ].join(" · ") : "";
        byId("risk-mmdb").textContent = mmdbStates[data.mmdb_status] || "—";
        const body = byId("risk-bans");
        body.textContent = "";
        if (!data.bans.data.length) {
            const cell = body.insertRow().insertCell();
            cell.colSpan = 5;
            cell.className = "text-center text-muted py-4";
            cell.textContent = "暂无封禁记录";
        }
        for (const row of data.bans.data) {
            const tr = body.insertRow();
            const active = !row.released_at && (row.dynamic || row.expires_at * 1000 > Date.now());
            const state = active ? "封禁中" : row.released_at ? "已解除" : "已到期";
            const details = row.metadata && classes[row.metadata.risk_class]
                ? " · " + classes[row.metadata.risk_class] + " · " + row.metadata.unique_ips + " 个 IP / 同 IP " + row.metadata.same_ip_hits + " 次"
                : "";
            for (const value of [
                row.type === "ip" ? row.ip : [row.email || "未关联", row.user_id || "—", row.token || "原 Token 不可用"].join(" / "),
                [{ auto: "自动", manual: "手动" }[row.source], row.reason].filter(Boolean).join(" / ") + details,
                row.dynamic ? (active ? "恢复至 40 分" : "—") : timestamp(row.expires_at),
                state + (row.another_active_ban ? " · 另有有效封禁" : "")
            ]) tr.insertCell().textContent = value;
            const button = document.createElement("button");
            button.type = "button";
            button.className = "ant-btn ant-btn-sm";
            button.textContent = active ? (row.dynamic ? "恢复 70 分并解封" : "解除此条") : "删除";
            button.onclick = () => {
                if (!active && !window.confirm("删除这条封禁记录？")) return;
                run(async () => {
                    await request(active ? "release" : "delete", { id: row.id });
                    await load();
                }, button);
            };
            tr.insertCell().append(button);
        }
        previous.disabled = data.bans.current_page <= 1;
        next.disabled = data.bans.current_page >= data.bans.last_page;
        byId("risk-page").textContent = data.bans.current_page + " / " + data.bans.last_page;
        if (!rulesLoaded) {
            for (const field of rules.querySelectorAll('select[name="mode"], textarea[name]')) {
                field.value = data.rules[field.name] || "";
            }
            rules.elements.allowlist_only.checked = !!data.rules.allowlist_only;
            rules.querySelector("fieldset").disabled = false;
            rulesStatus.textContent = "修改后自动保存";
            rulesLoaded = true;
        }
    }

    async function run(action, button, errorTarget = message) {
        if (button) button.disabled = true;
        try { await action(); }
        catch (error) {
            if (errorTarget === message) message.className = "ant-tag ant-tag-red";
            errorTarget.textContent = error.message;
        }
        finally { if (button) button.disabled = false; }
    }

    run(() => load());
    filter.onsubmit = event => {
        event.preventDefault();
        page = 1;
        run(() => load());
    };
    previous.onclick = () => { page--; run(() => load()); };
    next.onclick = () => { page++; run(() => load()); };
    const updateBanTarget = () => {
        const isIp = ban.elements.type.value === "ip";
        byId("risk-ban-account").classList.toggle("d-none", isIp);
        byId("risk-ban-ip").classList.toggle("d-none", !isIp);
        byId("risk-ban-ip").classList.toggle("d-block", isIp);
        ban.elements.account.disabled = isIp;
        ban.elements.ip.disabled = !isIp;
        ban.elements.account.required = !isIp;
        ban.elements.ip.required = isIp;
    };
    ban.elements.type.onchange = updateBanTarget;
    byId("risk-new").onclick = () => {
        ban.reset();
        banError.textContent = "";
        updateBanTarget();
        banDialog.hidden = false;
        banDialog.showModal();
    };
    const closeBan = () => {
        banDialog.hidden = true;
        if (banDialog.open) banDialog.close();
    };
    banDialog.addEventListener("cancel", event => {
        event.preventDefault();
        closeBan();
    });
    byId("risk-cancel-ban").onclick = closeBan;
    ban.onsubmit = event => {
        event.preventDefault();
        const payload = Object.fromEntries(new FormData(ban));
        banError.textContent = "";
        run(async () => {
            await request("ban", payload);
            closeBan();
            page = 1;
            run(() => load());
        }, ban.querySelector('[type="submit"]'), banError);
    };
    function saveRules() {
        clearTimeout(saveTimer);
        saveTimer = null;
        const version = saveVersion;
        const payload = Object.fromEntries(new FormData(rules));
        payload.allowlist_only = rules.elements.allowlist_only.checked;
        saveQueue = saveQueue.then(async () => {
            if (version !== saveVersion) return;
            rulesStatus.textContent = "保存中…";
            try {
                await request("rules", payload);
                if (version === saveVersion) {
                    showMode(payload.mode);
                    rulesStatus.textContent = "已保存";
                }
            } catch (error) {
                if (version === saveVersion) rulesStatus.textContent = "保存失败：" + error.message;
            }
        });
        return saveQueue;
    }
    rules.oninput = () => {
        saveVersion++;
        clearTimeout(saveTimer);
        rulesStatus.textContent = "等待保存…";
        saveTimer = setTimeout(saveRules, 1500);
    };
    const test = byId("risk-test");
    test.onsubmit = event => {
        event.preventDefault();
        run(async () => {
            const result = await request("test", Object.fromEntries(new FormData(test)));
            const output = byId("risk-test-result");
            if (result.block_only) {
                output.textContent = "仅拦截 · 跳过 IP 评分和 Token 计数";
                return;
            }
            const action = { block: "拦截", observe: "观察", allow: "放行" }[result.action];
            const delta = result.delta > 0 ? "+" + result.delta : result.delta;
            output.textContent = [
                action, classes[result.class], result.trusted ? "跳过 IP 评分" : null,
                result.asn, result.idc_exempt ? "机房扣分豁免" : result.idc ? "机房 IP" : null,
                result.trusted ? null : "基础记分 " + delta,
            ].filter(Boolean).join(" · ");
        }, test.querySelector("button"), byId("risk-test-result"));
    };
    return () => {
        if (saveTimer) saveRules();
        loadId++;
    };
};
