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
        @media (max-width: 767.98px) {
            .v2board-table-action.admin-node-toolbar {
                position: static;
                display: grid;
                grid-template-columns: minmax(0, 1fr) auto;
                row-gap: 8px;
            }
            .admin-node-toolbar .admin-node-search {
                grid-column: 1 / -1;
                width: 100% !important;
                margin-left: 0 !important;
            }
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
<script src="/assets/admin/connection-ip.js?v={{$version}}-15"></script>
<script src="/assets/admin/subscribe-protocol-rules.js?v={{$version}}-3"></script>
<script src="/assets/admin/umi.js?v={{$version}}-49"></script>
</body>

</html>
