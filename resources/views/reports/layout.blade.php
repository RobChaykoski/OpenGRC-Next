<!DOCTYPE html>
<html>
<head>
    <title>{{ config('app.name') }} report</title>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <style>

        @page { margin: 100px 50px 85px 50px; }

        body {
            font-family: "DejaVu Sans", sans-serif;
            font-size: 10pt;
            line-height: 1.4;
            color: #1f2937;
        }

        h1, h2, h3 {
            color: #111827;
            font-weight: bold;
        }

        h1 { font-size: 20pt; }
        h2 { font-size: 14pt; }
        h3 { font-size: 11pt; }

        p { margin: 0 0 8px 0; }

        .page-break {
            page-break-after: always;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 14px;
            margin-bottom: 28px;
        }

        tr {
            page-break-inside: avoid;
        }

        th, td {
            border: 1px solid #d1d5db;
            padding: 6px 8px;
            text-align: left;
            vertical-align: top;
            font-size: 9pt;
        }

        th {
            background-color: #1375a0;
            color: #ffffff;
            font-weight: bold;
        }

        tr:nth-child(even) td {
            background-color: #f9fafb;
        }

        .complete, .effective, .applicable {
            background-color: #d1fae5;
            color: #065f46;
        }

        .noteffective {
            background-color: #fee2e2;
            color: #991b1b;
        }

        .partiallyeffective, .inprogress {
            background-color: #fef3c7;
            color: #92400e;
        }

        .unknown, .notapplicable, .nottested {
            background-color: #f3f4f6;
            color: #4b5563;
        }

        #header { position: fixed; left: 0px; top: -75px; right: 0px; height: 35px; text-align: center; }
        #footer { position: fixed; left: 0px; bottom: -55px; right: 0px; height: 35px; }
        #footer .page:after { content: counter(page, numeric); }

    </style>

</head>
<body>

@yield('content')

</body>
</html>
