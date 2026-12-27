<!DOCTYPE html>
<html>

<head>
    <link rel="stylesheet" href="/assets/admin/components.chunk.css?v={{$version}}">
    <link rel="stylesheet" href="/assets/admin/umi.css?v={{$version}}">
    <link rel="stylesheet" href="/assets/admin/custom.css?v={{$version}}">
    <style>
        .admin-nowrap-table .ant-table-thead > tr > th,
        .admin-nowrap-table .ant-table-tbody > tr > td {
            white-space: nowrap;
            word-break: normal !important;
            overflow-wrap: normal;
        }

        @media (orientation: portrait) and (max-width: 767px) {
            .admin-order-table .ant-table-thead > tr > th,
            .admin-order-table .ant-table-tbody > tr > td {
                white-space: nowrap;
                word-break: normal !important;
                overflow-wrap: normal;
            }
        }
        .admin-node-toolbar .admin-node-mobile { display: none; }

        @media (max-width: 767.98px) {
            .v2board-table-action.admin-node-toolbar {
                position: static;
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 10px;
                box-sizing: border-box;
            }
            .admin-node-toolbar .admin-node-desktop { display: none; }
            .admin-node-toolbar .admin-node-mobile,
            .admin-node-toolbar > .ant-btn {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                gap: 6px;
            }
            .admin-node-toolbar > .ant-btn,
            .admin-node-toolbar .admin-node-search {
                width: 100% !important;
                min-width: 0;
                height: 40px;
                margin: 0 !important;
                border-radius: 6px;
                box-sizing: border-box;
            }
            .admin-node-toolbar .admin-node-add {
                grid-column: 2;
                grid-row: 1;
                background: #1769cf;
                border-color: #1769cf;
                color: #fff;
            }
            .admin-node-toolbar .admin-node-add .admin-node-mobile { margin-left: 0; }
            .admin-node-toolbar .admin-node-batch { grid-area: 1 / 1; }
            .admin-node-toolbar .admin-node-sort,
            .admin-node-toolbar .admin-node-search { grid-column: 1 / -1; }
            .admin-node-toolbar .admin-node-search { font-size: 16px; }
            .admin-node-toolbar + .v2board-table {
                padding-top: 0;
            }
        }
    </style>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,minimum-scale=1,user-scalable=no">
    <title>{{$title}}</title>
    <!-- <link rel="stylesheet" href="https://fonts.googleapis.com/css?family=Nunito+Sans:300,400,400i,600,700"> -->
    <script>window.routerBase = "/";</script>
    <script>
        window.settings = {
            title: '{{$title}}',
            theme: {
                sidebar: '{{$theme_sidebar}}',
                header: '{{$theme_header}}',
                color: '{{$theme_color}}',
            },
            version: '{{$version}}',
            background_url: '{{$background_url}}',
            logo: '{{$logo}}',
            secure_path: '{{$secure_path}}',
            risk_enabled: @json((bool) config('risk.enabled'))
        }
    </script>
</head>

<body>
<div id="root"></div>
<script src="/assets/admin/vendors.async.js?v={{$version}}"></script>
<script src="/assets/admin/components.async.js?v={{$version}}"></script>
<script src="/assets/admin/risk.js?v={{$version}}-8"></script>
<script src="/assets/admin/node-access.js?v={{$version}}"></script>
<script src="/assets/admin/subscribe-exempt-accounts.js?v={{$version}}"></script>
<script src="/assets/admin/umi.js?v={{$version}}-23"></script>
</body>

</html>
