(() => {
    let Editor;

    async function request(node, suffix, payload) {
        const base = (window.settings.host || location.origin).replace(/\/$/, "");
        const prefix = window.settings.secure_path.replace(/^\/+|\/+$/g, "");
        const endpoint = base + "/api/v1/" + prefix + "/server/manage/access" + suffix;
        const target = { type: node.type, id: node.id };
        const response = await fetch(payload ? endpoint : endpoint + "?" + new URLSearchParams(target), {
            method: payload ? "POST" : "GET",
            headers: {
                Accept: "application/json",
                "Content-Type": "application/json",
                Authorization: window.localStorage.getItem("authorization") || "",
            },
            body: payload ? JSON.stringify({ ...target, ...payload }) : undefined,
        });
        const result = await response.json();
        if (!response.ok) throw new Error(result.message || "下发范围请求失败");
        return result.data;
    }

    window.renderV2BoardNodeAccess = (React, node, visible) => {
        if (!node || !node.id || !visible) return null;

        if (!Editor) {
            const element = React.createElement;
            Editor = class extends React.Component {
                constructor(props) {
                    super(props);
                    this.state = { mode: "groups", entries: "", preview: null, inherited: null, busy: true, ready: false, error: "", saved: false };
                }

                async componentDidMount() {
                    this.mounted = true;
                    try {
                        const data = await request(this.props.node, "");
                        if (this.mounted) this.setState({
                            mode: data.mode,
                            entries: data.users.map(user => user.id).join("\n"),
                            preview: { users: data.users, unmatched: [] },
                            inherited: data.inherited_from,
                            ready: true,
                        });
                    } catch (error) {
                        if (this.mounted) this.setState({ error: error.message });
                    } finally {
                        if (this.mounted) this.setState({ busy: false });
                    }
                }

                componentWillUnmount() {
                    this.mounted = false;
                }

                async preview() {
                    const entries = Array.from(new Set(this.state.entries.split(/\r?\n/).map(value => value.trim()).filter(Boolean)));
                    this.setState({ busy: true, error: "", preview: null, saved: false });
                    try {
                        const preview = await request(this.props.node, "/preview", { entries });
                        if (this.mounted) this.setState({ preview });
                    } catch (error) {
                        if (this.mounted) this.setState({ error: error.message });
                    } finally {
                        if (this.mounted) this.setState({ busy: false });
                    }
                }

                async save() {
                    const { mode, preview } = this.state;
                    const userIds = mode === "selected" ? preview.users.map(user => user.id) : [];
                    this.setState({ busy: true, error: "", saved: false });
                    try {
                        await request(this.props.node, "", { mode, user_ids: userIds });
                        if (this.mounted) this.setState({ saved: true });
                    } catch (error) {
                        if (this.mounted) this.setState({ error: error.message });
                    } finally {
                        if (this.mounted) this.setState({ busy: false });
                    }
                }

                render() {
                    const { mode, entries, preview, inherited, busy, ready, error, saved } = this.state;
                    const id = "node-access-" + this.props.node.type + "-" + this.props.node.id;
                    const editable = ready && !inherited;
                    const canSave = editable && !busy && (mode === "groups" ||
                        (preview && !preview.unmatched.length && preview.users.every(user => user.email !== null)));
                    return element("div", { className: "form-group border rounded p-3" },
                        element("label", { htmlFor: id, className: "font-weight-bold" }, "下发范围"),
                        inherited && element("p", { className: "text-muted" }, "继承源节点 #" + inherited + " 的名单，请在源节点编辑。"),
                        element("select", {
                            id,
                            className: "form-control",
                            value: mode,
                            disabled: !editable || busy,
                            onChange: event => this.setState({ mode: event.target.value, preview: null, saved: false }),
                        },
                            element("option", { value: "groups" }, "按节点组下发"),
                            element("option", { value: "selected" }, "仅指定用户")),
                        mode === "selected" && element(React.Fragment, null,
                            element("p", { className: "text-muted my-2" }, "每行填写一个邮箱或用户 ID。用户还需属于节点允许的组，空名单表示无人获准。"),
                            element("textarea", {
                                className: "form-control",
                                rows: 4,
                                "aria-label": "指定用户邮箱或 ID",
                                value: entries,
                                disabled: !editable || busy,
                                onChange: event => this.setState({ entries: event.target.value, preview: null, saved: false }),
                            }),
                            editable && element("button", {
                                type: "button", className: "ant-btn mt-2", disabled: busy, onClick: () => this.preview(),
                            }, "预览名单"),
                            preview && element("div", { className: "mt-2" },
                                element("div", null, "匹配 " + preview.users.length + " 个账号"),
                                preview.users.length > 0 && element("ul", { className: "list-unstyled mb-0" },
                                    preview.users.map(user => element("li", { key: user.id }, "#" + user.id + " " + (user.email || "账号已删除")))),
                                preview.unmatched.length > 0 && element("p", { className: "text-danger" },
                                    "未匹配：" + preview.unmatched.join("、")))),
                        editable && element("button", {
                            type: "button", className: "ant-btn ant-btn-primary mt-2", disabled: !canSave, onClick: () => this.save(),
                        }, "保存下发范围"),
                        element("div", { role: "status", className: error ? "text-danger mt-2" : "text-muted mt-2" },
                            error || (busy ? "处理中…" : saved ? "下发范围已保存" : "")));
                }
            };
        }

        return React.createElement(Editor, { key: node.type + ":" + node.id, node });
    };
})();
