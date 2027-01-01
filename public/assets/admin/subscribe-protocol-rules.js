(() => {
    const names = ["Shadowsocks", "VMess", "VLESS", "Trojan", "AnyTLS", "TUIC", "Hysteria", "Hysteria2"];
    const label = value => names.find(name => name.toLowerCase() === value) || value;
    const endpoint = (host, port) => (host?.includes(":") ? "[" + host + "]" : host || "原地址") + ":" + (port || "原端口");
    const entryText = entry => ([entry.protocol && label(entry.protocol), entry.node, entry.source_host, entry.source_port]
        .filter(Boolean).join(" · ") || "全部节点") + " → " + endpoint(entry.host, entry.port);
    async function request(action, payload) {
        const base = (window.settings.host || location.origin).replace(/\/$/, "");
        const path = window.settings.secure_path.replace(/^\/+|\/+$/g, "");
        const response = await fetch(base + "/api/v1/" + path + "/subscribeProtocolRule/" + action, {
            method: payload ? "POST" : "GET",
            cache: "no-store",
            headers: {
                Accept: "application/json", "Content-Type": "application/json",
                Authorization: localStorage.getItem("authorization") || ""
            },
            body: payload ? JSON.stringify(payload) : undefined
        });
        const result = await response.json();
        const valid = action === "preview" ? Array.isArray(result.data?.requested) : Array.isArray(result.data?.rules);
        if (!response.ok || !valid) {
            const first = Object.values(result.errors || {})[0];
            throw new Error(first?.[0] || result.message || "无法读取协议规则，请检查数据库迁移。");
        }
        return result.data;
    }

    let Rules;
    window.renderV2BoardProtocolRules = (React, enabled, defaults) => {
        const h = React.createElement;
        if (!Rules) Rules = class extends React.Component {
            state = {rules: [], defaults: [], ready: false, busy: true, draft: null, error: ""};

            componentDidMount() { this.run("fetch"); }
            componentWillUnmount() { this.closed = true; }

            async run(action, payload) {
                if (this.pending) return;
                this.pending = true;
                this.setState({busy: true, error: "", result: null});
                try {
                    const data = await request(action, payload);
                    if (!this.closed) this.setState(action === "preview"
                        ? {result: data, page: 0} : {...data, ready: true, draft: null});
                } catch (error) {
                    if (!this.closed) this.setState({error: error.message});
                } finally {
                    this.pending = false;
                    if (!this.closed) this.setState({busy: false});
                }
            }

            move(from, to) {
                const ids = this.state.rules.map(row => row.id);
                if (!Number.isInteger(from) || from === to || from < 0 || from >= ids.length || to < 0 || to >= ids.length) return;
                ids.splice(to, 0, ids.splice(from, 1)[0]);
                this.run("sort", {ids});
            }

            button(text, onClick, disabled = false, style = "") {
                return h("button", {type: "button", className: "ant-btn ant-btn-sm mr-1 mb-1 " + style,
                    disabled: disabled || this.state.busy, onClick}, text);
            }

            tester(test) {
                const change = patch => this.setState({test: {...test, ...patch}, result: null, error: ""});
                const input = (key, title, placeholder, maxLength) => h("label", {className: "d-block mb-2"}, title,
                    h("input", {type: "text", className: "form-control mt-1", autoComplete: "off", maxLength,
                        placeholder, value: test[key], onChange: e => change({[key]: e.target.value})}));
                return h("div", null,
                    h("fieldset", {disabled: this.state.busy, style: {minWidth: 0}},
                        h("p", {className: "text-muted"}, "使用已保存的规则。只测试 UA 可留空用户，填写用户后可查看节点和回退结果。不会实际拉取订阅。"),
                        input("ua", "User-Agent（留空测试默认协议）", "例如 Mihomo/1.19.0", 2048),
                        input("account", "测试用户（可选）", "用户 ID 或完整邮箱", 255),
                        h("label", {className: "d-block mb-2"}, h("input", {type: "checkbox", checked: test.app,
                            onChange: e => change({app: e.target.checked})}), " 使用 App 配置接口（固定 YAML）"),
                        !test.app && input("flag", "订阅格式 flag（可选）", "留空自动识别，例如 meta、sing-box、general", 128),
                        this.button("开始测试", () => this.run("preview", {...test, flag: test.app ? "" : test.flag}), false, "ant-btn-primary"),
                        this.button("返回列表", () => this.setState({test: null, result: null, error: ""}))),
                    this.state.result && this.report(this.state.result));
            }

            report(data) {
                const {rule, nodes, available, delivered} = data;
                const page = this.state.page, size = 20;
                const breakdown = counts => Object.entries(counts).map(([k, n]) => label(k) + " " + n).join("、") || "无";
                const line = (title, value) => h("div", {className: "mb-2"}, h("strong", {className: "mr-2"}, title), value);
                const total = counts => Object.values(counts).reduce((a, b) => a + b, 0);
                return h("div", {className: "mt-3", style: {overflowWrap: "anywhere"}, "aria-live": "polite"},
                    !data.enabled && h("p", {className: "text-warning"}, "总开关已关闭，以下为模拟开启后的结果。"),
                    line("命中规则", rule ? rule.name + "（ID " + rule.id + "，优先级 " + rule.sort + "）" : "使用默认协议"),
                    rule && line("命中正则", h("code", {style: {whiteSpace: "pre-wrap"}}, rule.expression)),
                    line("订阅格式", data.format),
                    line("入口映射", rule?.entries?.length ? (data.fallback ? "已回退，使用原入口" :
                        rule.entries.map((entry, i) => h("div", {key: i}, (i + 1) + ". " + entryText(entry)))) : "原入口"),
                    line("指定协议", data.requested.map(label).join("、")),
                    rule && line("无可用节点时", rule.fallback ? "回退默认协议" : "不下发节点"),
                    nodes === null ? h("p", {className: "text-muted"}, "未指定用户，未计算可用节点和实际回退。") :
                    h("div", null,
                        line("用户 #" + data.user_id + " 可用节点 " + total(available), breakdown(available)),
                        line("触发回退", data.fallback ? "是，改用 " + data.effective.map(label).join("、") : "否"),
                        line("最终下发 " + nodes.length, breakdown(delivered)),
                        !nodes.length && h("p", {className: "text-warning"}, "没有符合用户权限、所选协议和订阅格式的节点。"),
                        nodes.length > 0 && h("div", {className: "table-responsive"},
                            h("table", {className: "table table-hover mb-2"},
                                h("thead", null, h("tr", null, ["节点 ID", "协议", "下发名称", "下发入口"].map(t => h("th", {key: t}, t)))),
                                h("tbody", null, nodes.slice(page * size, (page + 1) * size).map(node =>
                                    h("tr", {key: node.type + "-" + node.id},
                                        h("td", null, node.type + ":" + node.id),
                                        h("td", null, label(node.protocol)), h("td", null, node.name),
                                        h("td", null, node.host ? endpoint(node.host, node.port) : "原入口")))))),

                        nodes.length > size && h("div", null,
                            this.button("上一页", () => this.setState({page: page - 1}), page === 0),
                            h("span", {className: "mr-2"}, (page + 1) + " / " + Math.ceil(nodes.length / size)),
                            this.button("下一页", () => this.setState({page: page + 1}), (page + 1) * size >= nodes.length)),
                        h("small", {className: "text-muted"}, "仅预览权限范围内的线路，不含流量提示或模板内置节点。未模拟订阅开启窗口和请求风控。")));
            }

            entryEditor(draft, change) {
                const entries = draft.entries || [];
                const update = (index, patch) => change({entries: entries.map((row, i) => i === index ? {...row, ...patch} : row)});
                const move = (index, offset) => {
                    const rows = entries.slice();
                    rows.splice(index + offset, 0, rows.splice(index, 1)[0]);
                    change({entries: rows});
                };
                return h("div", {className: "my-3"},
                    h("div", {className: "d-flex align-items-center flex-wrap"},
                        h("strong", {className: "mr-auto"}, "入口映射（可选）"),
                        this.button("添加入口", () => change({entries: entries.concat({})}), entries.length >= 500)),
                    h("p", {className: "text-muted mb-2"}, "每个节点按顺序使用第一条匹配的映射。匹配条件留空表示不限，下发字段留空保留原值。未匹配或回退默认协议时使用原入口。"),
                    entries.length > 0 && h("p", {className: "text-muted"}, "后缀替换示例：*.old.example → *.new.example。仅改变连接地址和端口，请确认入口已转发至对应节点，TLS 的 SNI 和证书仍需匹配。"),
                    entries.map((row, i) => {
                        const field = (key, title, placeholder, port = false) => h("label", {className: "col-12 col-sm-6 col-lg-4 mb-2"},
                            title, h("input", {className: "form-control", type: port ? "number" : "text",
                                min: port ? 1 : undefined, max: port ? 65535 : undefined, maxLength: 255,
                                placeholder, value: row[key] ?? "", onChange: e => update(i, {[key]: e.target.value})}));
                        return h("div", {key: i, className: "border-top py-2"},
                            h("div", {className: "d-flex flex-wrap align-items-center"},
                                h("strong", {className: "mr-auto"}, "入口 " + (i + 1)),
                                this.button("↑", () => move(i, -1), i === 0),
                                this.button("↓", () => move(i, 1), i === entries.length - 1),
                                this.button("移除", () => change({entries: entries.filter((_, n) => n !== i)}))),
                            h("div", {className: "form-row"},
                                h("label", {className: "col-12 col-sm-6 col-lg-4 mb-2"}, "匹配协议",
                                    h("select", {className: "form-control", value: row.protocol || "",
                                        onChange: e => update(i, {protocol: e.target.value})},
                                        h("option", {value: ""}, "全部已选协议"),
                                        names.map(name => h("option", {key: name, value: name.toLowerCase(),
                                            disabled: !draft.protocols.includes(name.toLowerCase())}, name)))),
                                field("node", "匹配节点", "如 v2node:522 或 trojan:15"),
                                field("source_host", "原地址", "域名、IP 或 *.old.example"),
                                field("source_port", "原端口", "不限", true),
                                field("host", "下发地址", "域名、IP 或 *.new.example"),
                                field("port", "下发端口", "保留原端口", true)));
                    }));
            }

            editor(draft) {
                const change = patch => this.setState({draft: {...draft, ...patch}, error: ""});
                const input = (title, key, options) => h("label", {className: "d-block mb-3"}, title,
                    h(key === "ua_regex" ? "textarea" : "input", {
                        ...options, className: "form-control mt-1", value: draft[key], required: true,
                        onChange: e => change({[key]: e.target.value})
                    }));
                const save = () => {
                    if (!draft.name.trim() || !draft.ua_regex.trim() || !draft.protocols.length) {
                        return this.setState({error: "请填写名称、UA 正则并至少选择一种协议。"});
                    }
                    const {id, name, ua_regex, protocols, fallback, enable, sort} = draft;
                    const entries = draft.entries || [];
                    for (const [i, row] of entries.entries()) {
                        if (!row.host?.trim() && !row.port) return this.setState({error: "入口 " + (i + 1) + " 请填写下发地址或端口。"});
                        if (row.protocol && !protocols.includes(row.protocol)) return this.setState({error: "入口 " + (i + 1) + " 的协议未勾选，请重新选择。"});
                    }
                    this.run("save", {id, name, ua_regex, protocols, fallback, enable, sort, entries});
                };
                return h("fieldset", {disabled: this.state.busy, style: {minWidth: 0}},
                    h("div", {className: "font-w600 mb-3"}, draft.id ? "编辑规则" : "添加规则"),
                    input("规则名称", "name", {maxLength: 128, placeholder: "例如 Mihomo"}),
                    input("优先级（数字越小越优先）", "sort", {type: "number", min: 0, max: 4294967295}),
                    input("UA 正则（每行一条，不带分隔符，不区分大小写，任一条匹配即可）", "ua_regex",
                        {maxLength: 2048, rows: 4, placeholder: "^mihomo\n^clash[. _-]*meta", spellCheck: false}),
                    h("div", {className: "mb-1"}, "下发协议（可多选）"),
                    h("div", {className: "d-flex flex-wrap mb-2"}, names.map(name => {
                        const key = name.toLowerCase(), checked = draft.protocols.includes(key);
                        return h("label", {key, className: "mr-3 mb-2"}, h("input", {
                            type: "checkbox", checked,
                            onChange: () => change({protocols: checked ? draft.protocols.filter(v => v !== key) : draft.protocols.concat(key)})
                        }), " " + name);
                    })),
                    this.entryEditor(draft, change),
                    [["fallback", "所选协议均无可用节点时回退默认协议（关闭后不下发节点）"], ["enable", "启用规则"]].map(([key, text]) =>
                        h("label", {key, className: "d-block mb-2"}, h("input", {
                            type: "checkbox", checked: !!Number(draft[key]), onChange: e => change({[key]: Number(e.target.checked)})
                        }), " " + text)),
                    this.button("保存规则", save, false, "ant-btn-primary"),
                    this.button("取消", () => this.setState({draft: null, error: ""})));
            }

            table(rules) {
                if (!rules.length) return h("div", {className: "text-muted"}, "暂无 UA 规则，启用后按默认协议下发。");
                const cell = {whiteSpace: "nowrap", verticalAlign: "middle"};
                return h("div", {className: "table-responsive"}, h("table", {className: "table table-hover mb-0"},
                    h("thead", null, h("tr", null, ["优先级", "规则名称", "UA 正则", "下发协议", "入口映射", "无可用节点", "状态", "操作"].map(
                        text => h("th", {key: text, style: cell}, text)))),
                    h("tbody", null, rules.map((row, index) => {
                        const active = Number(row.enable) === 1;
                        return h("tr", {key: row.id,
                            onDragOver: e => { if (this.from != null) e.preventDefault(); },
                            onDrop: e => { e.preventDefault(); this.move(this.from, index); this.from = null; }
                        },
                        h("td", {style: cell}, h("span", {draggable: !this.state.busy, style: {cursor: "grab"},
                            title: "拖动排序", onDragStart: e => { this.from = index; e.dataTransfer.setData("text/plain", String(row.id)); },
                            onDragEnd: () => { this.from = null; }}, "☰ " + row.sort + " "),
                            this.button("↑", () => this.move(index, index - 1), !index),
                            this.button("↓", () => this.move(index, index + 1), index === rules.length - 1)),
                        h("td", {style: cell}, row.name),
                        h("td", {style: {whiteSpace: "pre-wrap", overflowWrap: "anywhere", minWidth: 150, maxWidth: 320}}, row.ua_regex),
                        h("td", {style: cell}, row.protocols.map(label).join("、")),
                        h("td", {style: cell}, row.entries?.length ? row.entries.length + " 条" : "原入口"),
                        h("td", {style: cell}, Number(row.fallback) ? "回退默认协议" : "不下发节点"),
                        h("td", {style: cell}, active ? "已启用" : "已禁用"),
                        h("td", {style: cell},
                            this.button("编辑", () => this.setState({draft: {...row}, error: ""})),
                            this.button(active ? "禁用" : "启用", () => this.run("toggle", {id: row.id, enable: active ? 0 : 1})),
                            this.button("删除", () => {
                                if (window.confirm("确认删除规则「" + row.name + "」？删除后无法恢复。")) this.run("drop", {id: row.id});
                            }, false, "ant-btn-danger")));
                    }))));
            }

            render() {
                const {draft, rules, busy, ready, error, test} = this.state;
                const defaults = this.props.defaults || this.state.defaults;
                const enabled = this.props.enabled ?? this.state.enabled;
                const add = () => this.setState({error: "", draft: {
                    name: "", ua_regex: "", sort: Math.min(4294967295, Number(rules[rules.length - 1]?.sort || 0) + 1),
                    protocols: defaults.slice(), fallback: 1, enable: 1
                }});
                return h("section", {className: "p-3 border-bottom"},
                    h("div", {className: "d-flex flex-wrap align-items-center mb-2"},
                        h("strong", {className: "mr-auto pr-2"}, "UA 协议下发规则"),
                        !draft && !test && this.button("UA 规则测试", () => this.setState({
                            test: {ua: "", flag: "", account: "", app: false}, error: "", result: null
                        }), !ready),
                        !draft && !test && this.button("刷新", () => this.run("fetch")),
                        !draft && !test && this.button("添加规则", add, !ready, "ant-btn-primary")),
                    ready && !test && h("p", {className: "text-muted mb-2"},
                        enabled ? "默认下发 " + defaults.map(label).join("、") + "。" : "协议下发未开启，请在订阅设置中开启。保存的规则暂不生效。",
                        "按优先级从小到大匹配，同值按 ID 升序。首条命中即覆盖默认协议。拖动或上下移动后按顺序重新编号。"),
                    busy && h("div", {role: "status"}, "处理中…"),
                    test ? this.tester(test) : draft ? this.editor(draft) : ready && this.table(rules),
                    error && h("div", {role: "alert", className: "text-danger mt-2"}, error));
            }
        };
        return h(Rules, {enabled, defaults});
    };
})();
