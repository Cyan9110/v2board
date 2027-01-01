window.v2BoardDeliveryHistory = delivery => {
    let rule = "未记录";
    if (delivery) {
        rule = !delivery.enabled ? "协议规则未开启" : delivery.rule_id == null ? "默认协议" :
            delivery.rule_name + "（ID " + delivery.rule_id + "）";
        if (delivery.fallback) rule += " · 已回退默认协议";
    }
    const protocols = delivery?.protocols?.join("、") || "未记录";
    return ["命中规则　" + rule, "下发协议　" + protocols];
};

window.mountV2BoardConnectionIps = (container, subscription = false) => {
    // Only static markup is inserted as HTML. All report values use textContent.
    container.innerHTML = `
    <form>
        <div class="form-row">
            <label class="col-6 col-lg-2">统计范围
                <select name="days" class="form-control">
                    <option value="1">今日</option><option value="7">近 7 日</option>
                    <option value="30" selected>近 30 日</option><option value="">自定义日期</option>
                </select>
            </label>
            <label class="col-6 col-lg-2">地址类型
                <select name="family" class="form-control">
                    <option value="">全部</option><option value="4">IPv4</option><option value="6">IPv6</option>
                </select>
            </label>
            <label class="col-12 col-lg-4">IP 地址或网段
                <input type="search" class="form-control" name="ip" maxlength="64" placeholder="例如 192.0.2.0/24">
            </label>
            <label class="col-12 col-lg-4">用户
                <input type="search" class="form-control" name="account" maxlength="255" placeholder="完整邮箱或用户 ID">
            </label>
        </div>
        <fieldset class="form-row" data-dates hidden disabled>
            <label class="col-12 col-sm-6">开始日期<input class="form-control" type="date" name="start" required></label>
            <label class="col-12 col-sm-6">结束日期<input class="form-control" type="date" name="end" required></label>
        </fieldset>
        <div class="form-row">
            ${subscription ? '<label class="col-12 col-lg-4">客户端 UA<input class="form-control" type="search" name="ua" maxlength="255" placeholder="客户端名称或版本"></label>' :
                '<label class="col-12 col-lg-4">节点<input class="form-control" type="search" name="node" maxlength="255" placeholder="节点名称或 ID"></label>'}
            <label class="col-6 col-lg-3">归属地<input class="form-control" type="search" name="region" maxlength="100" placeholder="国家、省或城市"></label>
            <label class="col-6 col-lg-3">运营商 / ASN<input class="form-control" type="search" name="operator" maxlength="100" placeholder="移动或 AS4134"></label>
            <label class="col-12 col-lg-2">最少关联账户<input class="form-control" type="number" name="min_accounts" min="1" max="100000000" placeholder="不限"></label>
        </div>
        ${subscription ? `<div class="form-row">
            <label class="col-6 col-lg-4">订阅格式<input class="form-control" type="search" name="protocol" maxlength="64" placeholder="如 Singbox、ClashMeta"></label>
            <label class="col-6 col-lg-3">最少拉取次数<input class="form-control" type="number" name="min_pulls" min="1" max="100000000" placeholder="不限"></label>
        </div>` : ""}
        <div class="d-flex flex-wrap align-items-center mt-1 mb-3">
            <button type="submit" class="ant-btn ant-btn-primary mr-2">查询</button>
            <button type="button" class="ant-btn mr-2" data-reset>重置</button>
            <button type="button" class="ant-btn" data-refresh>刷新</button>
            <button type="button" class="ant-btn ml-2" data-compare title="按用户、统计范围和地址类型比对">IP 交叉分析</button>
            <small class="text-muted ml-2">按 IP 去重，每 5 分钟入库。${subscription ? "仅统计符合筛选条件的成功拉取。" : "账户数和节点数按筛选范围计算。"}</small>
        </div>
    </form>
    <p role="status" class="text-muted mb-2"></p>
    <div class="ant-table ant-table-small">
        <div class="table-responsive">
            <table class="w-100 text-nowrap" aria-label="${subscription ? "订阅" : "连接"} IP 记录">
                <thead class="ant-table-thead"><tr>
                    <th>IP 地址</th><th>归属地</th><th>运营商 / ASN</th>
                    <th data-sort="accounts">关联账户</th>${subscription ?
                    '<th data-sort="agents">UA 种类</th><th data-sort="formats">格式种类</th><th data-sort="pulls">拉取次数</th><th data-sort="first_seen">首次拉取</th><th data-sort="last_seen">最后拉取</th>' :
                    '<th data-sort="nodes">使用节点</th><th data-sort="reports">上报次数</th><th data-sort="first_seen">首次活跃</th><th data-sort="last_seen">最后活跃</th>'}
                </tr></thead>
                <tbody class="ant-table-tbody"></tbody>
            </table>
        </div>
    </div>
    <div class="d-flex align-items-center justify-content-end flex-wrap mt-3" style="gap:8px">
        <select class="ant-input" aria-label="每页条数" style="width:auto" data-size>
            <option value="10">10 条/页</option><option value="20" selected>20 条/页</option>
            <option value="50">50 条/页</option><option value="100">100 条/页</option>
        </select>
        <button class="ant-btn" data-prev>上一页</button>
        <span data-page></span>
        <button class="ant-btn" data-next>下一页</button>
    </div>`;

    const get = selector => container.querySelector(selector);
    const form = get("form"), fields = form.elements, body = get("tbody"), status = get('[role="status"]');
    const prev = get("[data-prev]"), next = get("[data-next]"), size = get("[data-size]");
    const url = (window.settings.host || location.origin).replace(/\/$/, "") + "/api/v1/" +
        window.settings.secure_path.replace(/^\/+|\/+$/g, "") + (subscription ? "/subscribeIp/fetch" : "/connectionIp/fetch");
    const headers = Array.from(container.querySelectorAll("th[data-sort]"));
    let sort = "last_seen", direction = "desc", filters = {}, offsets = [0], nextOffset = null, request;
    const dates = get("[data-dates]");
    const toggleDates = () => { dates.hidden = dates.disabled = fields.days.value !== ""; };
    fields.days.onchange = toggleDates;
    for (const header of headers) {
        const button = document.createElement("button");
        button.className = "btn btn-link p-0 text-dark";
        button.textContent = header.textContent;
        header.textContent = "";
        header.appendChild(button);
        button.onclick = () => {
            direction = sort === header.dataset.sort && direction === "desc" ? "asc" : "desc";
            sort = header.dataset.sort;
            load([0]);
        };
    }
    function message(text) {
        body.textContent = "";
        const cell = body.insertRow().insertCell();
        cell.colSpan = subscription ? 9 : 8;
        cell.className = "text-center text-muted py-4";
        cell.textContent = text;
    }
    function render(data) {
        const format = new Intl.DateTimeFormat("zh-CN", {
            timeZone: data.timezone, year: "numeric", month: "2-digit", day: "2-digit",
            hour: "2-digit", minute: "2-digit", second: "2-digit", hourCycle: "h23"
        });
        body.textContent = "";
        for (const record of data.records) {
            const row = body.insertRow();
            row.className = "ant-table-row";
            const values = [record.ip, record.location || "未知", [record.operator, record.asn].filter(Boolean).join(" · ") || "未知",
                record.accounts, ...(subscription ? [record.agents, record.formats, record.pulls] : [record.nodes, record.reports]), format.format(record.first_seen * 1000), format.format(record.last_seen * 1000)];
            values.forEach((value, index) => {
                const cell = row.insertCell();
                if (index !== 0 && index !== 3) {
                    cell.textContent = value;
                    return;
                }
                const link = document.createElement("button");
                link.type = "button";
                link.className = "btn btn-link p-0";
                link.title = "查看关联账户";
                link.textContent = value;
                link.onclick = () => window.openV2BoardIpAccounts(record.ip, {start: data.start, end: data.end}, subscription);
                cell.appendChild(link);
            });
        }
        if (!data.records.length) message(data.next == null ? "此范围内没有更多匹配记录" : "本批暂无匹配记录，可继续检索");
        for (const key of ["start", "end"]) {
            fields[key].min = data.earliest;
            fields[key].max = data.today;
            if (!fields[key].value || dates.disabled) fields[key].value = data[key];
        }
        if (subscription && data.retention && fields.days.dataset.retention !== String(data.retention)) {
            const select = fields.days, current = select.value, defaultDays = Math.min(30, data.retention);
            select.dataset.retention = String(data.retention);
            select.textContent = "";
            for (const days of new Set([1, Math.min(7, data.retention), defaultDays, data.retention])) {
                select.add(new Option(days === 1 ? "今日" : "近 " + days + " 日", String(days), days === defaultDays));
            }
            select.add(new Option("自定义日期", ""));
            select.value = current ? String(Math.min(Number(current), data.retention)) : "";
        }
        status.textContent = (subscription && data.enabled === false ? "统计已关闭，仅显示历史记录 · " : "") +
            data.start + " 至 " + data.end + " · " + data.timezone + " · 本页 " + data.records.length + " 个 IP" +
            (filters.region || filters.operator ? " · 本批检索 " + data.scanned + " 个 IP" : "");
        nextOffset = data.next;
        next.disabled = nextOffset == null;
        next.textContent = !next.disabled && data.records.length < Number(size.value) ? "继续检索" : "下一页";
        prev.disabled = offsets.length === 1;
        get("[data-page]").textContent = "第 " + offsets.length + " 页";
    }
    async function load(pages) {
        if (request) request.abort();
        const controller = request = new AbortController();
        prev.disabled = next.disabled = true;
        get("[data-page]").textContent = "";
        status.textContent = "";
        message("正在查询…");
        for (const header of headers) {
            const current = header.dataset.sort === sort;
            header.setAttribute("aria-sort", !current ? "none" : direction === "desc" ? "descending" : "ascending");
            header.firstChild.textContent = header.firstChild.textContent.replace(/ [↑↓↕]$/, "") +
                (!current ? " ↕" : direction === "desc" ? " ↓" : " ↑");
        }
        try {
            const response = await fetch(url, {
                method: "POST", signal: controller.signal, cache: "no-store",
                headers: {Accept: "application/json", "Content-Type": "application/json", Authorization: localStorage.getItem("authorization") || ""},
                body: JSON.stringify({...filters, sort, direction, offset: pages[pages.length - 1], size: Number(size.value)})
            });
            const result = await response.json();
            if (controller.signal.aborted) return;
            if (!response.ok || !result.data) throw new Error(result.message || "查询失败，请重试");
            offsets = pages;
            render(result.data);
        } catch (error) {
            if (controller.signal.aborted) return;
            message(error.message || "查询失败，请重试");
        }
    }
    function search() {
        filters = {};
        for (const [key, value] of new FormData(form)) if (value.trim()) filters[key] = value.trim();
        load([0]);
    }
    form.onsubmit = event => { event.preventDefault(); search(); };
    get("[data-reset]").onclick = () => {
        form.reset();
        toggleDates();
        sort = "last_seen";
        direction = "desc";
        search();
    };
    get("[data-compare]").onclick = () => {
        const account = fields.account.value.trim();
        if (!account) {
            fields.account.setCustomValidity("交叉分析需要用户 ID 或完整邮箱");
            fields.account.reportValidity();
            fields.account.setCustomValidity("");
            return;
        }
        if (!form.reportValidity()) return;
        const range = fields.days.value ? {days: Number(fields.days.value)} :
            {start: fields.start.value, end: fields.end.value};
        window.openIpComparison(account, range, fields.family.value);
    };
    get("[data-refresh]").onclick = () => load(offsets);
    size.onchange = () => load([0]);
    prev.onclick = () => load(offsets.slice(0, -1));
    next.onclick = () => load(offsets.concat(nextOffset));
    search();
    if (subscription) {
        const cleanup = mountSubscriptionAnomalies(container, url.replace(/fetch$/, "anomalies"), id => {
            form.reset();
            fields.days.value = "1";
            fields.account.value = id;
            toggleDates();
            search();
            form.scrollIntoView({block: "center"});
        });
        return () => { cleanup(); if (request) request.abort(); };
    }
    const cleanupOnline = mountOnlineIps(container, url.replace(/fetch$/, "online"));
    const cleanupStats = mountIpStatistics(container, url.replace(/fetch$/, "statistics"));
    return () => {
        cleanupStats();
        cleanupOnline();
        if (request) request.abort();
    };
};

function createIpDialog(title) {
    const base = (window.settings.host || location.origin).replace(/\/$/, "") + "/api/v1/" +
        window.settings.secure_path.replace(/^\/+|\/+$/g, "") + "/";
    const dialog = document.createElement("dialog");
    dialog.className = "border-0 rounded shadow p-0";
    dialog.style.cssText = "width:820px;max-width:calc(100vw - 24px);max-height:85vh;overflow-wrap:anywhere;color:inherit";
    dialog.setAttribute("aria-label", title);
    function add(parent, tag, text, classes = "") {
        const item = document.createElement(tag);
        item.className = classes;
        item.textContent = text;
        parent.appendChild(item);
        return item;
    }
    function button(parent, label, action) {
        const item = add(parent, "button", label, "btn btn-light btn-sm mr-1 my-1");
        item.type = "button";
        item.onclick = action;
        return item;
    }
    const header = add(dialog, "div", "", "d-flex align-items-center justify-content-between border-bottom p-3 bg-white");
    header.style.cssText = "position:sticky;top:0;z-index:1";
    add(header, "strong", title, "mr-2");
    const close = () => dialog.close();
    button(header, "关闭", close);
    const body = add(dialog, "div", "", "px-3 pb-3");
    let pending;
    dialog.onclose = () => {
        if (pending) pending.abort();
        window.removeEventListener("hashchange", close);
        dialog.remove();
    };
    window.addEventListener("hashchange", close);
    dialog.onkeydown = event => event.stopPropagation();
    document.body.appendChild(dialog);
    dialog.showModal();

    function reset() {
        body.textContent = "";
        dialog.scrollTop = 0;
    }
    async function load(path, params, render, back) {
        if (pending) pending.abort();
        const request = pending = new AbortController();
        reset();
        add(body, "div", "正在加载…", "py-3");
        try {
            const response = await fetch(base + path, {
                method: params ? "POST" : "GET", signal: request.signal, cache: "no-store",
                headers: {Accept: "application/json", "Content-Type": "application/json",
                    Authorization: localStorage.getItem("authorization") || ""},
                body: params ? JSON.stringify(params) : undefined
            });
            const result = await response.json();
            if (!response.ok || !result.data) throw new Error(result.message || "加载失败");
            if (request.signal.aborted) return;
            reset();
            render(result);
        } catch (error) {
            if (request.signal.aborted) return;
            reset();
            add(body, "div", error.message, "text-danger py-2");
            if (back) button(body, "返回账户", back);
            button(body, "重试", () => load(path, params, render, back));
        }
    }
    function pager(page, pages, go) {
        if (pages <= 1) return;
        const bar = add(body, "div", "", "text-center mt-2");
        button(bar, "上一页", () => go(page - 1)).disabled = page <= 1;
        add(bar, "span", page + " / " + pages, "mx-2");
        button(bar, "下一页", () => go(page + 1)).disabled = page >= pages;
    }
    return {body, add, button, reset, load, pager};
}

window.openV2BoardIpAccounts = (ip, range, subscription = false, includeMapped = false) => {
    const {body, add, button, reset, load, pager} = createIpDialog((subscription ? "订阅关联账户 · " : "关联账户 · ") + ip);
    function accounts(page) {
        if (includeMapped) range = {...range, include_mapped: 1};
        load(subscription ? "subscribeIp/accounts" : "connectionIp/accounts", {ip, ...range, page}, ({data}) => {
            range = {start: data.start, end: data.end};
            if (includeMapped) range.include_mapped = 1;
            const time = value => new Date(value * 1000).toLocaleString("zh-CN", {timeZone: data.timezone, hour12: false});
            function list() {
                reset();
                add(body, "div", data.start + " 至 " + data.end + " · 共 " + data.total + " 个账户", "mt-3 font-weight-bold");
                add(body, "small", subscription ? "列出该时段内使用此 IP 成功拉取订阅的全部账户，不限 UA 和格式。共用 IP 不代表共用账户。" : "列出该时段内所有节点的历史记录。共用 IP 不代表共用账户。", "text-muted");
                for (const row of data.records) {
                    const card = add(body, "div", "", "border-bottom py-2");
                    const user = row.account;
                    const label = "#" + row.user_id + " · " + (user ? user.email : "账户已删除");
                    add(card, "strong", label);
                    add(card, "div", subscription ?
                        row.active_days + " 天 · " + row.pulls + " 次拉取 · " + row.agents + " 种 UA · " + row.formats + " 种格式" :
                        row.nodes + " 个节点 · 活跃 " + row.active_days + " 天 · 上报 " + row.reports + " 次");
                    add(card, "div", "首次 " + time(row.first_seen) + " · 最近 " + time(row.last_seen), "text-muted");
                    if (!user) continue;
                    function heading(title) {
                        button(body, "← 返回账户", list);
                        add(body, "div", label + " · " + title, "font-weight-bold my-2");
                    }
                    button(card, "账户详情", () => {
                        reset();
                        heading("账户详情");
                        const gb = bytes => (bytes / 1073741824).toFixed(2) + " GB";
                        add(body, "div", "账户状态　" + (+user.banned ? "已封禁" : "正常"));
                        add(body, "div", "注册时间　" + time(user.created_at));
                        add(body, "div", "订阅套餐　" + (user.plan_name || "无"));
                        add(body, "div", "到期时间　" + (user.expired_at ? time(user.expired_at) : user.plan_name ? "长期有效" : "—"));
                        add(body, "div", "已用流量　" + gb(+user.u + +user.d) + " / " + gb(user.transfer_enable));
                    });
                    function orders(current) {
                        const query = new URLSearchParams({current, pageSize: 10, "filter[0][key]": "user_id",
                            "filter[0][condition]": "=", "filter[0][value]": row.user_id});
                        load("order/fetch?" + query, null, result => {
                            heading("全部订单（" + result.total + "）");
                            for (const order of result.data) {
                                const status = ["待支付", "开通中", "已取消", "已完成", "已折抵"][order.status] || "未知";
                                const item = add(body, "div", "", "border-top py-2");
                                add(item, "div", order.trade_no + " · " + (order.plan_name || "—"));
                                add(item, "div", time(order.created_at) + " · " + (order.total_amount / 100).toFixed(2) + " · " + status);
                            }
                            pager(current, Math.ceil(result.total / 10), orders);
                        }, list);
                    }
                    function history(current) {
                        const params = {id: row.user_id, ip, ...range, page: current};
                        if (!subscription) params.days = 365;
                        load(subscription ? "user/subscribeIpDetails" : "user/ipHistory", params, result => {
                            heading((subscription ? "拉取历史（" : "连接历史（") + data.start + " 至 " + data.end + "）");
                            if (!result.data.records.length) add(body, "div", "暂无记录");
                            for (const record of result.data.records) {
                                const item = add(body, "div", "", "border-top py-2");
                                if (subscription) {
                                    add(item, "strong", record.record_date + " · " + (record.protocol || "格式未记录") + " · " + record.request_count + " 次");
                                    for (const text of window.v2BoardDeliveryHistory(record.delivery)) {
                                        add(item, "div", text).style.overflowWrap = "anywhere";
                                    }
                                    add(item, "div", "UA　" + (record.user_agent || "未记录或未提供"));
                                } else {
                                    const key = record.node_type + ":" + record.node_id;
                                    add(item, "div", (result.data.nodes[key] || key) + " · 上报 " + record.report_count + " 次");
                                }
                                add(item, "div", time(record.first_seen_at) + " 至 " + time(record.last_seen_at), "text-muted");
                            }
                            pager(result.data.page, result.data.pages, history);
                        }, list);
                    }
                    button(card, "订单", () => orders(1));
                    button(card, "交叉分析", () => window.openIpComparison(row.user_id, range));
                    button(card, subscription ? "拉取历史" : "连接历史", () => history(1));
                }
                pager(data.page, data.pages, accounts);
            }
            list();
        });
    }
    accounts(1);
};

function mountIpStatistics(container, url) {
    const panel = document.createElement("details");
    panel.className = "border-bottom mb-3 pb-2";
    panel.innerHTML = `
        <summary class="font-weight-bold text-primary" style="cursor:pointer">全站 IP 统计及地区分布</summary>
        <form class="d-flex flex-wrap align-items-center mt-2" style="gap:8px">
            <select class="ant-input" name="days" aria-label="全站统计范围" style="width:auto">
                <option value="1">今日</option><option value="7">近 7 日</option>
                <option value="30" selected>近 30 日</option><option value="">自定义日期</option>
            </select>
            <input class="ant-input" type="date" name="start" aria-label="统计开始日期" style="width:auto;display:none" required disabled hidden>
            <input class="ant-input" type="date" name="end" aria-label="统计结束日期" style="width:auto;display:none" required disabled hidden>
            <button class="ant-btn" type="submit">查询统计</button>
        </form>
        <small class="text-muted">独立统计全站已入库记录，不受下方列表筛选影响。统计结果缓存 5 分钟。</small>
        <div aria-live="polite" class="mt-2"></div>
        <section></section>`;
    container.prepend(panel);
    const form = panel.querySelector("form"), fields = form.elements;
    const status = panel.querySelector("[aria-live]"), result = panel.querySelector("section");
    let request, loaded = false;
    function add(parent, tag, text, classes = "") {
        const item = document.createElement(tag);
        item.className = classes;
        item.textContent = text;
        parent.appendChild(item);
        return item;
    }
    function render(data) {
        const total = data.ipv4 + data.ipv6;
        status.textContent = data.start + " 至 " + data.end + " · 生成于 " + data.generated + "（" + data.timezone + "）";
        for (const key of ["start", "end"]) {
            fields[key].min = data.earliest;
            fields[key].max = data.today;
            if (fields[key].disabled || !fields[key].value) fields[key].value = data[key];
        }
        if (!total) {
            add(result, "p", "所选日期暂无连接记录", "text-muted mt-2");
            return;
        }
        const metrics = add(result, "div", "", "row my-2");
        for (const [name, count] of [["独立 IP", total], ["IPv4", data.ipv4], ["IPv6", data.ipv6],
            ["多账户 IP", data.shared], ["活跃账户", data.summary.accounts], ["使用节点", data.summary.nodes],
            ["上报次数", data.summary.reports], ["多账户 IP 占比", (100 * data.shared / total).toFixed(2) + "%"]]) {
            const cell = add(metrics, "div", "", "col-6 col-lg-3 my-1");
            add(cell, "small", name, "text-muted");
            add(cell, "strong", count.toLocaleString(), "d-block");
        }
        add(result, "small", "独立 IP 按整个时段去重。多账户 IP 指关联至少两个账户的地址。", "text-muted");
        const columns = add(result, "div", "", "row my-2");
        const left = add(columns, "div", "", "col-12 col-lg-6 mb-2");
        const right = add(columns, "div", "", "col-12 col-lg-6 mb-2");
        function bars(parent, rows, denominator, percent) {
            parent.textContent = "";
            parent.style.cssText = "max-height:340px;overflow:auto";
            for (const row of rows) {
                const line = add(parent, "div", "", "d-flex justify-content-between mt-2");
                const label = add(line, "span", row.name, "mr-1");
                label.style.overflowWrap = "anywhere";
                const ratio = 100 * row.count / denominator;
                add(line, "span", row.count.toLocaleString() + (percent ? " · " + ratio.toFixed(2) + "%" : ""), "text-nowrap");
                const track = add(parent, "div", "", "progress mt-1");
                track.style.height = "5px";
                add(track, "div", "", "progress-bar").style.width = ratio + "%";
            }
            parent.scrollTop = 0;
        }
        add(left, "strong", "每日独立 IP", "d-block py-2");
        bars(add(left, "div", ""), data.trend.slice().reverse(), Math.max(1, ...data.trend.map(row => row.count)), false);
        const select = add(right, "select", "", "ant-input");
        select.setAttribute("aria-label", "分布维度");
        for (const [value, label] of Object.entries({country:"国家 / 地区", province:"省份", city:"城市", operator:"运营商"})) {
            add(select, "option", label + "分布").value = value;
        }
        const list = add(right, "div", "");
        select.onchange = () => bars(list, data.distribution[select.value], total, true);
        select.onchange();
    }
    async function load() {
        if (request) request.abort();
        const controller = request = new AbortController();
        result.textContent = "";
        status.textContent = "正在统计全站 IP…";
        try {
            const params = fields.days.value ? {days: fields.days.value} : {start: fields.start.value, end: fields.end.value};
            const response = await fetch(url, {
                method: "POST", signal: controller.signal, cache: "no-store",
                headers: {Accept: "application/json", "Content-Type": "application/json", Authorization: localStorage.getItem("authorization") || ""},
                body: JSON.stringify(params)
            });
            const payload = await response.json();
            if (controller.signal.aborted) return;
            if (!response.ok || !payload.data) throw new Error(payload.message || "加载失败，请重试");
            render(payload.data);
            loaded = true;
        } catch (error) {
            if (!controller.signal.aborted) status.textContent = error.message;
        }
    }
    fields.days.onchange = () => {
        for (const key of ["start", "end"]) {
            fields[key].disabled = !!fields.days.value;
            fields[key].style.display = fields.days.value ? "none" : "";
            fields[key].hidden = !!fields.days.value;
        }
        if (fields.days.value) load();
    };
    form.onsubmit = event => { event.preventDefault(); load(); };
    panel.ontoggle = () => {
        if (panel.open && !loaded && form.checkValidity()) load();
    };
    return () => {
        panel.ontoggle = null;
        if (request) request.abort();
    };
}

window.connectionIpFlags = {multiple: "多 IP 在线", city: "跨城市", province: "跨省", country: "跨国家 / 地区"};

function mountOnlineIps(container, url) {
    const panel = document.createElement("details");
    panel.className = "border-bottom mb-3 pb-2";
    panel.innerHTML = `
        <summary class="font-weight-bold text-primary" style="cursor:pointer">同时在线及跨地区检测 · 账户异常评分</summary>
        <form class="d-flex flex-wrap align-items-center mt-2" style="gap:8px">
            <select class="ant-input" name="mode" aria-label="检测类型" style="width:auto">
                <option value="multiple">多 IP 在线</option><option value="city">跨城市</option><option value="province">跨省</option>
                <option value="country">跨国家 / 地区</option><option value="all">全部在线账户</option>
            </select>
            <label class="mb-0">最少 IP 数 <input class="ant-input" type="number" name="minimum" value="1" min="1" max="10000" required style="width:90px"></label>
            <label class="mb-0">最低评分 <input class="ant-input" type="number" name="min_score" value="0" min="0" max="100" required style="width:80px"></label>
            <button class="ant-btn" type="submit">刷新检测</button>
            <button class="ant-btn" type="button" data-editor>配置风险规则</button>
        </form>
        <small class="text-muted">在线筛选依据最近 100 秒上报。评分仅统计 IPv4，地区评分合并今日已入库和当前在线的 IPv4 地址，不要求同时在线。跨城市仅比较已知城市。跨省仅比较同一国家或地区内已知的省级归属地。双栈、切换网络或定位偏差都可能产生多 IP，仅供核查。</small>
        <details class="mt-1 text-muted"><summary style="cursor:pointer">评分规则（满分 100 分）</summary>
            <div data-rules></div>
        </details>
        <div aria-live="polite" class="mt-2"></div>
        <section></section>
        <div class="my-2"><button class="ant-btn mr-2" data-back>上一批</button><button class="ant-btn" data-more>下一批</button></div>`;
    container.prepend(panel);
    const form = panel.querySelector("form"), fields = form.elements;
    const status = panel.querySelector("[aria-live]"), result = panel.querySelector("section");
    const back = panel.querySelector("[data-back]"), more = panel.querySelector("[data-more]");
    let request, cursors = [0], next;
    function add(parent, tag, text, classes = "") {
        const item = document.createElement(tag);
        item.className = classes;
        item.textContent = text;
        parent.appendChild(item);
        return item;
    }
    function render(data) {
        if (data.rules) {
            const r = data.rules;
            fields.min_score.disabled = !r.enabled;
            if (!r.enabled) fields.min_score.value = 0;
            const tiers = key => [1, 2, 3].map(i => r[key + i] + " 个 +" + r[key + "_points" + i] + " 分").join("，");
            panel.querySelector("[data-rules]").textContent = r.enabled ?
                "同时在线 " + tiers("live") + "。今日已入库 " + tiers("today") +
                "。跨城市 +" + r.city + " 分，跨省 +" + r.province + " 分，跨国家或地区 +" + r.country + " 分。每组只取最高分，总分上限 100 分。" +
                "中风险从 " + r.medium + " 分起，高风险从 " + r.high + " 分起。评分不会自动限制账户。" : "账户异常评分已关闭，在线检测仍正常运行。";
        }
        const time = ts => new Date(ts * 1000).toLocaleTimeString("zh-CN", {timeZone: data.timezone, hour12: false});
        status.textContent = time(data.timestamp) + " · " + data.timezone + " · 本批检查 " + data.scanned +
            " 个账户，匹配 " + data.records.length + " 个" + (data.next != null ? "，可继续检查下一批" : "");
        for (const row of data.records) {
            const card = add(result, "details", "", "border-bottom py-2");
            card.style.overflowWrap = "anywhere";
            const title = add(card, "summary", "#" + row.id + " " + row.email + " · " + Object.keys(row.live).length + " 个 IP");
            title.style.cursor = "pointer";
            for (const flag of row.flags) add(title, "span", window.connectionIpFlags[flag], "badge badge-light ml-1");
            if (row.risk) {
                add(title, "span", row.risk.score + " 分 · " + row.risk.level, "badge badge-light ml-1");
                add(card, "div", window.describeIpScore(row.risk), "text-muted my-2");
            }
            for (const [ip, reports] of Object.entries(row.live)) {
                const info = data.ip_info[ip] || {};
                const line = add(card, "div", "", "mt-2");
                const link = add(line, "button", ip, "btn btn-link p-0 mr-2 text-left");
                link.style.whiteSpace = "normal";
                link.style.overflowWrap = "anywhere";
                link.title = "查看近 30 日关联账户";
                link.onclick = () => window.openV2BoardIpAccounts(ip, {days: 30});
                add(line, "span", [info.country, info.province, info.city, info.operator, info.asn].filter(Boolean).join(" ") || "未知");
                for (const [node, ts] of Object.entries(reports)) {
                    add(card, "div", (data.nodes[node] || node) + " · " + time(ts), "text-muted");
                }
            }
        }
        next = data.next;
        more.disabled = next == null;
        back.disabled = cursors.length === 1;
    }
    async function load(pages) {
        if (!form.reportValidity()) return;
        if (request) request.abort();
        const controller = request = new AbortController();
        result.textContent = "";
        back.disabled = more.disabled = true;
        status.textContent = "正在检测…";
        try {
            const response = await fetch(url, {
                method: "POST", signal: controller.signal, cache: "no-store",
                headers: {Accept: "application/json", "Content-Type": "application/json", Authorization: localStorage.getItem("authorization") || ""},
                body: JSON.stringify({mode: fields.mode.value, minimum: fields.minimum.value, min_score: fields.min_score.value, after: pages[pages.length - 1]})
            });
            const payload = await response.json();
            if (controller.signal.aborted) return;
            if (!response.ok || !payload.data) throw new Error(payload.message || "检测失败，请重试");
            cursors = pages;
            render(payload.data);
        } catch (error) {
            if (!controller.signal.aborted) status.textContent = error.message;
        }
    }
    form.onsubmit = event => { event.preventDefault(); load([0]); };
    panel.querySelector("[data-editor]").onclick = () => window.editIpRiskRules(() => {
        fields.min_score.value = 0;
        load([0]);
    });
    fields.mode.onchange = fields.min_score.onchange = fields.minimum.onchange = () => load([0]);
    back.onclick = () => load(cursors.slice(0, -1));
    more.onclick = () => load(cursors.concat(next));
    panel.ontoggle = () => {
        if (panel.open) load([0]);
        else if (request) request.abort();
    };
    return () => {
        panel.ontoggle = null;
        if (request) request.abort();
    };
}

window.describeIpScore = risk => {
    const today = risk.today == null ? "连接历史不可用" : "今日已入库 " + risk.today + " 个 IPv4";
    const reasons = risk.reasons.map(item => item.label + " +" + item.points + " 分");
    const sub = risk.subscription;
    const extra = sub ? ["今日订阅 " + sub.score + " 分（" + sub.ips + " 个 IPv4，" + sub.pulls + " 次拉取，" + sub.agents + " 种 UA）"] : [];
    return ["当前在线 " + risk.online + " 个 IPv4", today, ...extra, ...reasons].join(" · ");
};

window.editIpRiskRules = async onSaved => {
    const base = (window.settings.host || location.origin).replace(/\/$/, "") + "/api/v1/" +
        window.settings.secure_path.replace(/^\/+|\/+$/g, "") + "/config/";
    const dialog = document.createElement("dialog");
    dialog.className = "border-0 rounded shadow p-3";
    dialog.style.cssText = "width:570px;max-width:calc(100vw - 24px);max-height:90vh;color:inherit";
    dialog.setAttribute("aria-label", "账户风险规则");
    dialog.innerHTML = `
        <div class="d-flex justify-content-between align-items-center mb-2">
            <strong>账户风险规则</strong><button type="button" class="ant-btn" data-close>关闭</button>
        </div>
        <form style="display:none">
            <label><input name="enabled" type="checkbox"> 启用账户异常评分</label>
            <div data-inputs></div>
            <small class="text-muted">连接与订阅分别计算地区分，再合并计入账户总分。每组取最高分，0 分表示该项不加分。总分上限 100 分。修改仅影响后续评分，不会自动封禁账户。</small>
            <div class="mt-3 d-flex flex-wrap" style="gap:8px">
                <button type="submit" class="ant-btn ant-btn-primary">保存规则</button>
                <button type="button" class="ant-btn" data-default>恢复默认值</button>
            </div>
        </form>
        <div role="status" class="mt-2">正在读取…</div>`;
    const form = dialog.querySelector("form"), fields = form.elements;
    const status = dialog.querySelector("[role=status]"), close = dialog.querySelector("[data-close]");
    const abort = new AbortController();
    const dismiss = () => dialog.close();
    dialog.onclose = () => {
        abort.abort();
        window.removeEventListener("hashchange", dismiss);
        dialog.remove();
    };
    close.onclick = dismiss;
    dialog.oncancel = event => { if (close.disabled) event.preventDefault(); };
    window.addEventListener("hashchange", dismiss);
    document.body.appendChild(dialog);
    dialog.showModal();
    async function request(path, body) {
        const response = await fetch(base + path, {
            method: body ? "POST" : "GET", signal: abort.signal, cache: "no-store",
            headers: {Accept: "application/json", "Content-Type": "application/json", Authorization: localStorage.getItem("authorization") || ""},
            body: body ? JSON.stringify(body) : undefined
        });
        const result = await response.json();
        if (!response.ok || !result.data) throw new Error(result.message || "配置请求失败，请重试");
        return result.data;
    }
    function input(key, label, min, max) {
        return `<label class="col-6">${label}<input class="form-control" name="${key}" type="number" min="${min}" max="${max}" required></label>`;
    }
    function pair(left, right) {
        return '<div class="form-row">' + left + right + '</div>';
    }
    const groups = [["live", "同时在线 IPv4", 3], ["today", "今日已入库 IPv4", 3],
        ["sub_ips", "今日订阅 IPv4 数", 2], ["sub_pulls", "今日成功拉取次数", 2], ["sub_agents", "今日订阅 UA 种类", 1]];
    let markup = "";
    for (const [key, title, tiers] of groups) {
        if (key === "sub_ips") {
            markup += pair(input("city", "连接跨城市加分", 0, 100), "") +
                pair(input("province", "连接跨省加分", 0, 100), input("country", "连接跨国家 / 地区加分", 0, 100)) +
                '<hr><label><input name="sub_enabled" type="checkbox"> 启用订阅异常评分</label>' +
                '<small class="d-block text-muted">仅计算今日已入库的成功拉取 IPv4。不同版本可能产生不同 UA，未记录及超限合并的 UA 不计入种类。</small>';
        }
        markup += '<strong class="d-block my-2">' + title + '</strong>';
        for (let i = 1; i <= tiers; i++) {
            markup += pair(input(key + i, "第 " + i + " 档起始数", 1, key === "sub_agents" ? 32 : key === "sub_pulls" ? 100000000 : 10000), input(key + "_points" + i, "加分", 0, 100));
        }
    }
    form.querySelector("[data-inputs]").innerHTML = markup +
        pair(input("sub_city", "订阅跨城市加分", 0, 100), "") +
        pair(input("sub_province", "订阅跨省加分", 0, 100), input("sub_country", "订阅跨国家 / 地区加分", 0, 100)) + "<hr>" +
        pair(input("medium", "中风险起分", 1, 99), input("high", "高风险起分", 2, 100));
    function fill(rules) {
        for (const [key, value] of Object.entries(rules)) {
            if (fields[key].type === "checkbox") fields[key].checked = !!value;
            else fields[key].value = value;
        }
    }
    try {
        const {rules, defaults} = (await request("fetch?key=ip_risk")).ip_risk;
        fill(rules);
        form.style.display = "";
        status.textContent = "";
        form.querySelector("[data-default]").onclick = () => {
            fill(defaults);
            status.textContent = "已填入默认值，保存后生效。";
        };
    } catch (error) {
        status.textContent = error.message;
        return;
    }
    form.onsubmit = async event => {
        event.preventDefault();
        if (close.disabled) return;
        const values = {enabled: Number(fields.enabled.checked), sub_enabled: Number(fields.sub_enabled.checked)};
        for (const [key, value] of new FormData(form)) if (fields[key].type !== "checkbox") values[key] = Number(value);
        for (const [key, title, tiers] of groups) {
            for (let i = 1; i < tiers; i++) {
                if (values[key + i] >= values[key + (i + 1)] || values[key + "_points" + i] > values[key + "_points" + (i + 1)]) {
                    status.textContent = title + " 各档数量须递增，分值不能逐档降低。";
                    return;
                }
            }
        }
        if (values.medium >= values.high) {
            status.textContent = "高风险起分须大于中风险起分。";
            return;
        }
        close.disabled = true;
        for (const field of fields) field.disabled = true;
        status.textContent = "正在保存…";
        try {
            await request("save", {ip_risk_rules: values});
            if (onSaved) onSaved();
            dialog.close();
        } catch (error) {
            status.textContent = error.message;
        } finally {
            close.disabled = false;
            for (const field of fields) field.disabled = false;
        }
    };
};

function mountSubscriptionAnomalies(container, url, inspect) {
    const panel = document.createElement("details");
    panel.className = "border-bottom mb-3 pb-2";
    panel.innerHTML = `
        <summary class="font-weight-bold text-primary" style="cursor:pointer">今日订阅异常检测</summary>
        <div class="d-flex align-items-center flex-wrap my-2" style="gap:8px">
            <label class="mb-0">最低订阅分 <input class="ant-input" type="number" min="1" max="100" required value="1" style="width:82px"></label>
            <button class="ant-btn" data-run>刷新检测</button>
            <button class="ant-btn" data-rules>配置风险规则</button>
        </div>
        <small class="text-muted">全站今日已入库的成功拉取，仅统计 IPv4。此处显示订阅分，用户管理显示合并连接评分后的总分。仅供核查，不自动封禁。</small>
        <div class="mt-2" aria-live="polite"></div>
        <section style="overflow-wrap:anywhere"></section>
        <button class="ant-btn mr-2 my-2" data-before>上一批</button>
        <button class="ant-btn" data-after>下一批</button>`;
    container.prepend(panel);
    const get = selector => panel.querySelector(selector);
    const minimum = get("input"), before = get("[data-before]"), after = get("[data-after]");
    const status = get("[aria-live]"), list = get("section");
    let request, pages = [0], next;
    async function load(cursors) {
        if (!minimum.reportValidity()) return;
        if (request) request.abort();
        const controller = request = new AbortController();
        before.disabled = after.disabled = true;
        list.textContent = "";
        status.textContent = "正在检测…";
        try {
            const response = await fetch(url, {
                method: "POST", signal: controller.signal, cache: "no-store",
                headers: {Accept: "application/json", "Content-Type": "application/json", Authorization: localStorage.getItem("authorization") || ""},
                body: JSON.stringify({minimum: minimum.value, after: cursors[cursors.length - 1]})
            });
            const result = await response.json();
            if (controller.signal.aborted) return;
            if (!response.ok || !result.data) throw new Error(result.message || "检测失败，请重试");
            const data = result.data;
            pages = cursors;
            next = data.next;
            status.textContent = !data.enabled ? "账户评分或订阅异常评分已关闭" :
                data.date + (data.collecting ? "" : " · 已停止采集") + " · 本批匹配 " + data.records.length + " 个账户" +
                (next == null ? "" : "，可继续检查下一批");
            for (const row of data.records) {
                const card = document.createElement("div");
                card.className = "border-bottom py-2";
                const title = document.createElement("strong");
                title.textContent = "#" + row.id + " · " + row.email + " · 订阅 " + row.risk.score + " 分";
                const counts = document.createElement("div");
                counts.textContent = row.risk.ips + " 个 IPv4 · " + row.risk.pulls + " 次拉取 · " + row.risk.agents + " 种 UA";
                const reasons = document.createElement("div");
                reasons.className = "text-muted";
                reasons.textContent = row.risk.reasons.map(item => item.label + " +" + item.points + " 分").join(" · ");
                const button = document.createElement("button");
                button.className = "btn btn-sm btn-light mt-1";
                button.textContent = "查看今日拉取 IP";
                button.onclick = () => inspect(row.id);
                const compare = document.createElement("button");
                compare.className = "btn btn-sm btn-light mt-1 ml-1";
                compare.textContent = "交叉分析";
                compare.onclick = () => window.openIpComparison(row.id, {days: 1});
                card.append(title, counts, reasons, button, compare);
                list.appendChild(card);
            }
            before.disabled = pages.length === 1;
            after.disabled = next == null;
        } catch (error) {
            if (!controller.signal.aborted) status.textContent = error.message;
        }
    }
    before.onclick = () => load(pages.slice(0, -1));
    after.onclick = () => load(pages.concat(next));
    get("[data-run]").onclick = minimum.onchange = () => load([0]);
    get("[data-rules]").onclick = () => window.editIpRiskRules(() => load([0]));
    panel.ontoggle = () => {
        if (panel.open) load([0]);
        else if (request) request.abort();
    };
    return () => {
        panel.ontoggle = null;
        if (request) request.abort();
    };
}

window.openIpComparison = (account, range = {days: 30}, family = "") => {
    const {body, add, button, load, pager} = createIpDialog("订阅与连接 IP 交叉分析");
    const labels = {all: "全部", both: "两边都有", subscription: "仅拉取", connection: "仅连接", same_day: "同日都有"};
    function select(parent, text, action, active) {
        const item = button(parent, text, action);
        if (active) item.classList.replace("btn-light", "btn-primary");
        item.setAttribute("aria-pressed", String(active));
    }
    function show(mode = "all", page = 1) {
        const params = {account: String(account), ...range, mode, page};
        if (family) params.family = family;
        load("subscribeIp/compare", params, ({data}) => {
            account = data.account.id;
            const counts = data.counts;
            const pulls = counts.both + counts.subscription, connections = counts.both + counts.connection;
            const percent = total => total ? (100 * counts.both / total).toFixed(1) + "%" : "—";
            const time = value => new Date(value * 1000).toLocaleString("zh-CN", {timeZone: data.timezone, hour12: false});
            add(body, "strong", "#" + account + " · " + data.account.email, "d-block mt-3");
            add(body, "div", data.start + " 至 " + data.end + " · " + data.timezone +
                (data.clipped ? " · 已按两边共同保存期限缩短" : ""), "text-muted");
            const dates = add(body, "div", "", "mt-1");
            for (const days of new Set([1, Math.min(7, data.retention), Math.min(30, data.retention), data.retention])) {
                select(dates, days === 1 ? "今日" : "近 " + days + " 日", () => {
                    range = {days};
                    show();
                }, range.days != null && Math.min(range.days, data.retention) === days);
            }
            const families = add(body, "div", "");
            for (const [key, label] of [["", "全部地址"], ["4", "IPv4"], ["6", "IPv6"]]) {
                select(families, label, () => { family = key; show(); }, family === key);
            }
            if (!data.collecting) add(body, "div", "订阅 IP 采集已关闭，仅比对已入库记录。", "text-warning");
            add(body, "div", "订阅 IP " + pulls + " 个，其中 " + percent(pulls) + " 有连接记录", "mt-2");
            add(body, "div", "连接 IP " + connections + " 个，其中 " + percent(connections) + " 有订阅记录");
            add(body, "small", "仅按此账户、日期和地址类型比对已入库记录。同日都有指同一 IP 在同一自然日出现过两类记录，不代表同时发生。网络切换、代理及采集时间差都可能影响结果。", "text-muted d-block my-2");
            const tabs = add(body, "div", "");
            for (const [key, label] of Object.entries(labels)) {
                select(tabs, label + " · " + counts[key], () => show(key), data.mode === key);
            }
            if (!data.records.length) add(body, "div", "当前分类暂无记录", "text-center text-muted py-3");
            for (const row of data.records) {
                const card = add(body, "div", "", "border-top py-2");
                const kind = !Number(row.pulls) ? "connection" : !Number(row.reports) ? "subscription" : "both";
                add(card, "strong", row.ip);
                add(card, "span", labels[kind] + (kind === "both" ? " · 同日 " + row.shared_days + " 天" : ""), "badge badge-light ml-2");
                const info = data.info[row.ip] || {};
                add(card, "div", [info.country, info.province, info.city, info.operator, info.asn].filter(Boolean).join(" · ") || "归属地未知", "text-muted");
                const period = {start: data.start, end: data.end};
                if (Number(row.pulls)) {
                    add(card, "div", "成功拉取 " + row.pulls + " 次 · " + time(row.pull_first) + " 至 " + time(row.pull_last));
                }
                if (Number(row.reports)) {
                    add(card, "div", "节点上报 " + row.reports + " 次 · " + time(row.node_first) + " 至 " + time(row.node_last));
                }
                if (Number(row.pulls)) button(card, "订阅关联账户", () => window.openV2BoardIpAccounts(row.ip, period, true));
                if (Number(row.reports)) button(card, "连接关联账户", () => window.openV2BoardIpAccounts(row.ip, period, false, true));
            }
            pager(data.page, data.pages, n => show(mode, n));
        });
    }
    show();
};
