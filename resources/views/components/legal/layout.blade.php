<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} | R R Travels Limited</title>
    <style>
        body {
            margin: 0;
            font-family: Arial, Helvetica, sans-serif;
            color: #172033;
            background: #f5f7fb;
            line-height: 1.6;
        }

        main {
            max-width: 920px;
            margin: 0 auto;
            padding: 48px 22px 72px;
        }

        article {
            background: #fff;
            border: 1px solid #dbe3ef;
            border-radius: 8px;
            padding: 34px;
            box-shadow: 0 18px 45px rgba(19, 34, 56, 0.08);
        }

        h1 {
            margin: 0 0 8px;
            font-size: 34px;
            line-height: 1.2;
        }

        h2 {
            margin-top: 28px;
            font-size: 20px;
        }

        p, li {
            font-size: 16px;
        }

        .muted {
            color: #5f6b7a;
        }

        .business-box {
            background: #eef8f6;
            border: 1px solid #b8e1da;
            border-radius: 8px;
            padding: 16px 18px;
            margin: 24px 0;
        }

        a {
            color: #0f766e;
        }
    </style>
</head>
<body>
<main>
    <article>
        {{ $slot }}
    </article>
</main>
</body>
</html>
