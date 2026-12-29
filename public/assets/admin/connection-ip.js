window.mountV2BoardConnectionIps = container => {
    // Only static markup is inserted as HTML. All report values use textContent.
    container.innerHTML = `
    <form>
        <div class="form-row">
            <label class="col-6 col-lg-2">统计范围
                <select name="days" class="form-control">
                    <option value="1">今日</option><option value="7">近 7 日</option>
                    <option value="30">近 30 日</option><option value="">自定义日期</option>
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
            <label class="col-12 col-lg-4">节点<input class="form-control" type="search" name="node" maxlength="255" placeholder="节点名称或 ID"></label>
            <label class="col-6 col-lg-3">归属地<input class="form-control" type="search" name="region" maxlength="100" placeholder="国家、省或城市"></label>
            <label class="col-6 col-lg-3">运营商 / ASN<input class="form-control" type="search" name="operator" maxlength="100" placeholder="移动或 AS4134"></label>
            <label class="col-12 col-lg-2">最少关联账户<input class="form-control" type="number" name="min_accounts" min="1" max="100000000" placeholder="不限"></label>
        </div>
        <div class="d-flex flex-wrap align-items-center mt-1 mb-3">
            <button type="submit" class="ant-btn ant-btn-primary mr-2">查询</button>
            <button type="button" class="ant-btn mr-2" data-reset>重置</button>
            <button type="button" class="ant-btn" data-refresh>刷新</button>
            <small class="text-muted ml-2">按 IP 去重，每 5 分钟入库。账户数和节点数按筛选范围计算。</small>
        </div>
    </form>
    <p role="status" class="text-muted mb-2"></p>
    <div class="ant-table ant-table-small">
        <div class="table-responsive">
            <table class="w-100 text-nowrap" aria-label="连接 IP 记录">
                <thead class="ant-table-thead"><tr>
                    <th>IP 地址</th><th>归属地</th><th>运营商 / ASN</th>
                    <th data-sort="accounts">关联账户</th><th data-sort="nodes">使用节点</th>
                    <th data-sort="reports">上报次数</th><th data-sort="first_seen">首次活跃</th><th data-sort="last_seen">最后活跃</th>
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
        window.settings.secure_path.replace(/^\/+|\/+$/g, "") + "/connectionIp/fetch";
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
        cell.colSpan = 8;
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
                record.accounts, record.nodes, record.reports, format.format(record.first_seen * 1000), format.format(record.last_seen * 1000)];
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
                link.onclick = () => window.openV2BoardIpAccounts(record.ip, {start: data.start, end: data.end});
                cell.appendChild(link);
            });
        }
        if (!data.records.length) message(data.next == null ? "此范围内没有更多匹配记录" : "本批暂无匹配记录，可继续检索");
        for (const key of ["start", "end"]) {
            fields[key].min = data.earliest;
            fields[key].max = data.today;
            if (!fields[key].value || dates.disabled) fields[key].value = data[key];
        }
        status.textContent = data.start + " 至 " + data.end + " · " + data.timezone + " · 本页 " + data.records.length + " 个 IP" +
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
    get("[data-refresh]").onclick = () => load(offsets);
    size.onchange = () => load([0]);
    prev.onclick = () => load(offsets.slice(0, -1));
    next.onclick = () => load(offsets.concat(nextOffset));
    search();
    const cleanupOnline = mountOnlineIps(container, url.replace(/fetch$/, "online"));
    const cleanupStats = mountIpStatistics(container, url.replace(/fetch$/, "statistics"));
    return () => {
        cleanupStats();
        cleanupOnline();
        if (request) request.abort();
    };
};

window.openV2BoardIpAccounts = (ip, range) => {
    const base = (window.settings.host || location.origin).replace(/\/$/, "") + "/api/v1/" +
        window.settings.secure_path.replace(/^\/+|\/+$/g, "") + "/";
    const dialog = document.createElement("dialog");
    dialog.className = "border-0 rounded shadow p-0";
    dialog.style.cssText = "width:820px;max-width:calc(100vw - 24px);max-height:85vh;overflow-wrap:anywhere;color:inherit";
    dialog.setAttribute("aria-label", "IP 关联账户");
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
    add(header, "strong", "关联账户 · " + ip, "mr-2");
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
    function accounts(page) {
        load("connectionIp/accounts", {ip, ...range, page}, ({data}) => {
            range = {start: data.start, end: data.end};
            const time = value => new Date(value * 1000).toLocaleString("zh-CN", {timeZone: data.timezone, hour12: false});
            function list() {
                reset();
                add(body, "div", data.start + " 至 " + data.end + " · 共 " + data.total + " 个账户", "mt-3 font-weight-bold");
                add(body, "small", "列出该时段内所有节点的历史记录。共用 IP 不代表共用账户。", "text-muted");
                for (const row of data.records) {
                    const card = add(body, "div", "", "border-bottom py-2");
                    const user = row.account;
                    const label = "#" + row.user_id + " · " + (user ? user.email : "账户已删除");
                    add(card, "strong", label);
                    add(card, "div", row.nodes + " 个节点 · 活跃 " + row.active_days + " 天 · 上报 " + row.reports + " 次");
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
                        load("user/ipHistory", {id: row.user_id, ip, days: 365, ...range, page: current}, result => {
                            heading("连接历史（" + data.start + " 至 " + data.end + "）");
                            if (!result.data.records.length) add(body, "div", "暂无记录");
                            for (const record of result.data.records) {
                                const key = record.node_type + ":" + record.node_id;
                                const item = add(body, "div", "", "border-top py-2");
                                add(item, "div", (result.data.nodes[key] || key) + " · 上报 " + record.report_count + " 次");
                                add(item, "div", time(record.first_seen_at) + " 至 " + time(record.last_seen_at), "text-muted");
                            }
                            pager(result.data.page, result.data.pages, history);
                        }, list);
                    }
                    button(card, "订单", () => orders(1));
                    button(card, "连接历史", () => history(1));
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

window.connectionIpFlags = {multiple: "多 IP 在线", province: "跨省", country: "跨国家 / 地区"};

function mountOnlineIps(container, url) {
    const panel = document.createElement("details");
    panel.className = "border-bottom mb-3 pb-2";
    panel.innerHTML = `
        <summary class="font-weight-bold text-primary" style="cursor:pointer">同时在线及跨地区检测</summary>
        <form class="d-flex flex-wrap align-items-center mt-2" style="gap:8px">
            <select class="ant-input" name="mode" aria-label="检测类型" style="width:auto">
                <option value="multiple">多 IP 在线</option><option value="province">跨省</option>
                <option value="country">跨国家 / 地区</option><option value="all">全部在线账户</option>
            </select>
            <label class="mb-0">最少 IP 数 <input class="ant-input" type="number" name="minimum" value="1" min="1" max="10000" required style="width:90px"></label>
            <button class="ant-btn" type="submit">刷新检测</button>
        </form>
        <small class="text-muted">按最近 100 秒的节点上报去重。跨省仅比较同一国家或地区内已知的省级归属地。双栈、切换网络或定位偏差都可能产生多 IP，仅供核查。</small>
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
        const time = ts => new Date(ts * 1000).toLocaleTimeString("zh-CN", {timeZone: data.timezone, hour12: false});
        status.textContent = time(data.timestamp) + " · " + data.timezone + " · 本批检查 " + data.scanned +
            " 个账户，匹配 " + data.records.length + " 个" + (data.next != null ? "，可继续检查下一批" : "");
        for (const row of data.records) {
            const card = add(result, "details", "", "border-bottom py-2");
            card.style.overflowWrap = "anywhere";
            const title = add(card, "summary", "#" + row.id + " " + row.email + " · " + Object.keys(row.live).length + " 个 IP");
            title.style.cursor = "pointer";
            for (const flag of row.flags) add(title, "span", window.connectionIpFlags[flag], "badge badge-light ml-1");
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
                body: JSON.stringify({mode: fields.mode.value, minimum: fields.minimum.value, after: pages[pages.length - 1]})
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
    fields.mode.onchange = fields.minimum.onchange = () => load([0]);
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
