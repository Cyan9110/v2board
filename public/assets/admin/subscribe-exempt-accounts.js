(() => {
    const endpoint = "/config/subscribeExemptAccounts";

    async function request(path, payload) {
        const base = (window.settings.host || location.origin).replace(/\/$/, "");
        const prefix = window.settings.secure_path.replace(/^\/+|\/+$/g, "");
        const response = await fetch(base + "/api/v1/" + prefix + path, {
            method: payload ? "POST" : "GET",
            headers: {
                Accept: "application/json",
                "Content-Type": "application/json",
                Authorization: window.localStorage.getItem("authorization") || "",
            },
            body: payload ? JSON.stringify(payload) : undefined,
        });
        const result = await response.json();
        if (!response.ok || result.data === false) throw new Error(result.message || "免开启账号请求失败");
        return result.data;
    }

    let Editor;
    window.renderV2BoardSubscribeExemptAccounts = React => {
        const element = React.createElement;
        if (!Editor) Editor = class extends React.Component {
            state = { entries: "", preview: null, legacy: false, legacyLines: [], busy: true, ready: false, message: "", error: "" };

            componentDidMount() {
                this.mounted = true;
                this.load();
            }

            componentWillUnmount() {
                this.mounted = false;
            }

            async perform(action) {
                this.setState({ busy: true, error: "", message: "" });
                try {
                    const state = await action();
                    if (this.mounted) this.setState(state);
                } catch (error) {
                    if (this.mounted) this.setState({ error: error.message });
                } finally {
                    if (this.mounted) this.setState({ busy: false });
                }
            }

            load() {
                return this.perform(async () => {
                    const data = await request(endpoint);
                    return {
                        ready: true,
                        entries: [...data.users.map(user => user.id), ...data.unmatched].join("\n"),
                        preview: data,
                        legacy: !!data.legacy,
                        legacyLines: data.legacy_unmatched_lines || [],
                    };
                });
            }

            preview() {
                const entries = [...new Set(this.state.entries.split(/\r\n|\n|\r/).map(line => line.trim()).filter(Boolean))];
                this.setState({ preview: null });
                return this.perform(async () => ({ preview: await request(endpoint + "/preview", { entries }) }));
            }

            save() {
                const { preview } = this.state;
                if (!preview || preview.unmatched.length) return;
                return this.perform(async () => {
                    const ids = preview.users.map(user => user.id);
                    await request("/config/save", { subscribe_manual_exempt_user_ids: ids });
                    return { entries: ids.join("\n"), legacy: false, legacyLines: [], message: "已保存免开启账号名单" };
                });
            }

            render() {
                const { entries, preview, legacy, legacyLines, busy, ready, message, error } = this.state;
                return element("div", { className: "text-left" },
                    element("textarea", {
                        className: "form-control mb-2", rows: 4, value: entries,
                        "aria-label": "免开启的账号", placeholder: "邮箱或用户 ID，每行一条", disabled: busy || !ready,
                        onChange: event => this.setState({ entries: event.target.value, preview: null, error: "", message: "" }),
                    }),
                    element("button", {
                        type: "button", className: "ant-btn mr-2", disabled: busy,
                        onClick: () => ready ? this.preview() : this.load(),
                    }, ready ? "匹配账号" : "重新读取"),
                    element("button", {
                        type: "button", className: "ant-btn ant-btn-primary", disabled: busy || !preview || !!preview.unmatched.length,
                        onClick: () => this.save(),
                    }, legacy ? "确认转换并保存" : "保存名单"),
                    legacy && element("p", { className: "text-muted mt-2 mb-0" },
                        "已载入旧 Token 名单中可匹配的账号，确认后切换为按用户 ID 豁免。"),
                    !!legacyLines.length && element("p", { className: "text-warning mt-2 mb-0" },
                        "旧名单第 " + legacyLines.join("、") + " 行未匹配到当前账号，可核对后补填邮箱或 ID。"),
                    preview && element("div", { className: "mt-2" },
                        element("div", null, "匹配 " + preview.users.length + " 个账号"),
                        !!preview.users.length && element("ul", { className: "list-unstyled mb-0" },
                            preview.users.map(user => element("li", { key: user.id }, "#" + user.id + " " + user.email))),
                        !!preview.unmatched.length && element("p", { className: "text-danger mb-0" },
                            "未匹配账号：" + preview.unmatched.join("、"))),
                    message && element("p", { className: "text-success mt-2 mb-0", role: "status" }, message),
                    error && element("p", { className: "text-danger mt-2 mb-0", role: "alert" }, error)
                );
            }
        };

        return element(Editor);
    };
})();
