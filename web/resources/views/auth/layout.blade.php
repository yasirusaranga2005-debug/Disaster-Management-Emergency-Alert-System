<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>@yield('title') | DMEAS</title>
    <style>

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font: 16px/1.45 "Segoe UI", Arial, sans-serif;
            background: #f4f5f6;
            color: #22272c;
        }

        /* Navigation Bar */

        header {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 17px max(5%, (100% - 1160px) / 2);
            background: #203952;
            color: white;
        }

        header strong {
            font-size: 22px;
        }

        header span {
            font-size: 15px;
            border-left: 1px solid #8291a0;
            margin-left: 6px;
            padding-left: 18px;
        }

        /* Registration Form */

        section {
            width: min(540px, 94%);
            margin: 36px auto;
            padding: 32px 40px 36px;
            background: white;
            border: 1px solid #d8dcdf;
            border-radius: 6px;
        }

        h1 {
            margin: 0;
            font-size: 29px;
            line-height: 1.25;
        }

        p {
            margin: 8px 0 22px;
            color: #505b65;
            font-size: 15px;
        }

        label {
            display: block;
            margin: 15px 0 5px;
            font-size: 15px;
            font-weight: 600;
        }

        /* Input Fields */

        input:not([type="checkbox"]),
        button {
            width: 100%;
            padding: 10px 12px;
            font: inherit;
            border: 1px solid #89939c;
            border-radius: 4px;
        }

        /* Show Password */

        label:not([for]) {
            display: flex;
            align-items: center;
            gap: 8px;
            font-weight: 400;
            cursor: pointer;
        }

        #show {
            margin: 0;
            width: 17px;
            height: 17px;
            accent-color: #214d76;
        }

        /* Registration Button */

        button {
            margin-top: 16px;
            background: #214d76;
            color: white;
            font-weight: 600;
            border: 0;
            cursor: pointer;
        }

        button:hover {
            background: #173957;
        }

        a {
            color: #214d76;
        }

        :focus-visible {
            outline: 3px solid #326fa6;
            outline-offset: 2px;
        }

        /* Error Messages */

        [role="alert"] {
            padding: 12px;
            color: #882525;
            border-left: 4px solid #ad3131;
            background: #fff4f3;
        }

        /* Laptop Screens */

        @media (min-width: 601px) and (max-height: 820px) {

            section {
                margin: 18px auto;
                padding-block: 22px;
            }

            label {
                margin-top: 12px;
            }

            p {
                margin-bottom: 16px;
            }
        }

        /* Mobile Screens */

        @media (max-width: 600px) {

            body {
                background: white;
            }

            header {
                padding: 14px 5%;
                gap: 8px;
            }

            header svg {
                width: 28px;
                flex-shrink: 0;
            }

            header strong {
                font-size: 18px;
            }

            header span {
                font-size: 12px;
                padding-left: 10px;
                margin: 0;
                text-wrap: balance;
            }

            section {
                width: 100%;
                margin: 0;
                padding: 26px 6%;
                border: 0;
            }

            h1 {
                font-size: 25px;
            }
        }

    </style>

    <link rel="stylesheet" href="{{ asset('dmeas-ui.css') }}">
</head>

@php
            $dmSigned = request()->routeIs(
            'dashboard',
            'reports.create',
            'my-reports.index',
            'officer.reviews.*',
            'routing.*',
            'alerts.*'
            ) && request()->user();
@endphp
<body class="dm-ui {{ $dmSigned ? 'dm-work' : 'dm-guest' }}">

    <main>

        <!-- Navigation Bar -->

        <header>

            <!-- DMEAS Logo -->

            <svg width="36"
                 height="36"
                 viewBox="0 0 40 40"
                 aria-hidden="true"
                 fill="none"
                 stroke="white"
                 stroke-width="2.3"
                 stroke-linecap="round">

                <path d="M9 4a16 16 0 0 0 0 23
                         M31 4a16 16 0 0 1 0 23
                         M13 9a9 9 0 0 0 0 13
                         M27 9a9 9 0 0 1 0 13
                         M13 36l7-20 7 20
                         M16 30h8"/>

                <circle cx="20"
                        cy="15.5"
                        r="4"
                        fill="#f6bf55"
                        stroke="none"/>

            </svg>

            <strong>DMEAS</strong>

            <span>
                Disaster Management and Emergency Alert System
            </span>

            @if($dmSigned)
            @include('dmeas-navigation')
        @endif
    </header>

        <!-- Registration Section -->

        <section id="dm-content" tabindex="-1">

            @if($dmSigned && request()->routeIs('dashboard') && request()->user()?->active
            && in_array(request()->user()->role?->code, ['civilian','officer','responder','admin'], true)
            && !in_array(request()->query('panel'), ['staff','invite'], true))
            @include('dmeas-overview')
        @endif
        @yield('content')

        </section>

    </main>

@if($dmSigned) @include('live-connection') @endif
</body>

</html>