<!DOCTYPE html>
<html lang="es">
    <head>
    @include('pdfs.shared.fonts')
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>{{ $documentTitle ?? 'Fakturamall' }}</title>
    </head>
    <style>

        @page {
            margin: 0;
        }

        /* Using fonts from storage/fonts - synced between local and server */
        body {
            font-family: 'DM Sans', Arial, sans-serif !important;
            background-color: {{ $company->secondary_color ?? '#F6F6F6' }};
            padding: 0;
            margin: 0;
            color: #454545;
            letter-spacing: 0 !important;
            word-spacing: normal !important;
        }

        .page-background {
            position: fixed;
            top: -50px;
            right: -50px;
            bottom: -50px;
            left: -50px;
            background-color: {{ $company->secondary_color ?? '#F6F6F6' }};
            z-index: -1;
        }

        .table-main {
            position: relative;
            z-index: 1;
            padding: 45px;
        }

        table {
            border-radius: 16px !important;
            border-spacing: unset;
            font-size: 12px;
            font-weight: 400;
        }

        .faktura {
            font-family: 'DM Sans', Arial, sans-serif !important;
            font-size: 36px;
            font-weight: 600;
            color: #454545;
            line-height: 0.6;
            display: inline-block;
            letter-spacing: 0 !important;
        }

        .table-items {
            font-family: 'DM Sans', Arial, sans-serif !important;
            margin-top: 16px;
            border-radius: 32px !important;
            letter-spacing: 0 !important;
            line-height: 100%;
        }

        .table-supplier {
            font-family: 'DM Sans', Arial, sans-serif !important;
            letter-spacing: 0 !important;
        }

        .classic-items {
            color: {{ $company->primary_color ?? '#E7E7E7' }};
            font-weight: 600 !important;
        }

        .classic-items td {
            border-bottom: 1px solid #E7E7E7 !important;
        }

        .box-logo {
            width: 160px;
            height: 72px;
            background: white;
            border-radius: 8px;
            position: relative;
            padding: 8px;
        }

        .box-logo img {
            display: block;
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
        }

        .data-from {
            padding: 16px;
        }

        .card-classic {
            background-color: #FFFFFF;
            border-radius: 8px !important;
            border: 1px solid #E7E7E7 !important;
        }

        .card-classic .title-classic {
            color: {{ $company->primary_color ?? '#E7E7E7' }}
        }

        .m-0 {
            margin: 0;
        }

        .mt-5 {
            margin-top: 5px;
        }

        .mt-10 {
            margin-top: 10px;
        }

        .mt-16 {
            margin-top: 16px;
        }

        .mt-20 {
            margin-top: 20px;
        }

        .info-total table tr {
            height: 20px;
            font-size: 12px;
        }

        .info-total .text {
            text-align: end;
        }

        .info-total .numbers {
            width: auto !important;
            text-align: end;
        }

        .info-total .summary {
            font-size: 24px;
            font-weight: 700;
            color: {{ $company->primary_color ?? '#E7E7E7' }};
        }

        .info-total .summary td {
            padding-top: 10px;
        }

        .info-supplier {
            display: flex;
            flex-direction: column;
            width: auto;
        }

        .style-supplier {
            color: #878787;
        }

        .table-supplier td {
            vertical-align: top;
        }

        .invoice-page {
            page-break-inside: avoid;
        }

        .invoice-page-break {
            page-break-after: always;
        }

        .page-number {
            text-align: right;
            color: {{ $company->primary_color ?? '#E7E7E7' }};
            font-size: 12px;
            font-weight: 600;
        }

        .pb-0 {
            padding-bottom: 0 !important;
        }

        /* --- Celdas principales de las secciones --- */
        .section-cell {
            padding-top: 4px;
        }

        .column-cell {
            width: 50%;
            vertical-align: top;
            padding-top: 4px;
        }

        /* --- Tablas de información (Key-Value) --- */
        .info-table {
            width: 100%;
            border-collapse: collapse;
        }

        .info-table td {
            padding: 0;
            padding-bottom: 6px;
        }

        .info-table .label {
            font-weight: 600;
            display: block;
            color: #454545;
            font-size: 10px;
            margin-bottom: 4px;
        }

        .info-table .value {
            font-size: 10px;
            background-color: #F6F6F6;
            padding: 8px;
            border-radius: 6px;
            border: 1px solid #E7E7E7;
            color: #5D5D5D;
        }

        .info-table .value2-box {
            background-color: {{ $company->primary_color ?? '#008C91' }};
            border-radius: 8px;
            padding-left: 4px;
            line-height: 0;
            font-size: 0;
        }

        .info-table .value2-text {
            font-size: 12px;
            line-height: 0.8;
            color: #5D5D5D;
            background-color: #E7E7E7;
            padding: 8px;
            border-radius: 4px;
            white-space: pre-line;
        }
    </style>
    <body>
        @php
            $rowHeight = 48;
            $reservedContentHeight = 250;
            $availableHeight = 790 - 45 - 45 - 200;
            $minSpacerPadding = 16;
            $rowsPerPage = max(1, (int) floor(($availableHeight - $reservedContentHeight - $minSpacerPadding) / $rowHeight));
            $invoicePages = collect($invoices)->chunk($rowsPerPage)->values();

            if ($invoicePages->isEmpty()) {
                $invoicePages = collect([collect()]);
            }

            $totalPages = $invoicePages->count();
        @endphp

        <div class="page-background"></div>

        <!------------------------- BILL TO---------------------------------->
        <div style="position: fixed; bottom: 236px; left: 45px; right: 45px;"
            <table width="100%">
                <tr>
                    <td class="column-cell">
                        <table class="info-table">
                            <tr>
                                <td>
                                    <div class="value2-box">
                                        <div class="value2-text">Vänligen ange fakturanummer vid betalning</div>
                                    </div>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>
            </table>
        </div>

        <div style="position: fixed; bottom: 45px; left: 45px; right: 45px; padding: 16px;" class="card-classic">
            <table width="100%" class="table-supplier style-supplier">
                <tr>
                    <td width="25%">
                        <p class="m-0 info-supplier">
                            <h4 class="font-weight-medium m-0">
                                Företagsnamn
                            </h4>
                            <span class="info-supplier">
                                <p class="m-0">{{ $company->company ?? '' }}</p>
                            </span>
                        </p>
                        <p class="m-0 info-supplier">
                            <h4 class="font-weight-medium m-0">
                                Telefon
                            </h4>
                            <span class="info-supplier">
                                <p class="m-0">{{ $company->phone ?? $company->landline ?? '' }}</p>
                            </span>
                        </p>
                        <p class="m-0 info-supplier">
                            <h4 class="font-weight-medium m-0">
                                Adress
                            </h4>
                            <span class="info-supplier">
                                <p class="m-0">{{ $company->address ?? '' }}</p>
                                <p class="m-0">{{ $company->postal_code ?? '' }}, {{ $company->street ?? '' }}</p>
                            </span>
                        </p>
                        @if(!is_null($company->swish ?? null))
                        <p class="m-0 info-supplier">
                            <h4 class="font-weight-medium m-0">
                                Swish
                            </h4>
                            <span class="info-supplier">
                                <span>{{ $company->swish ?? '' }}</span>
                            </span>
                        </p>
                        @endif
                    </td>
                    <td width="25%">
                        @if(!is_null($company->organization_number ?? null))
                        <p class="m-0 info-supplier">
                            <h4 class="font-weight-medium m-0">
                                Org.nr.
                            </h4>
                            <span class="info-supplier">
                                <span>{{ $company->organization_number ?? '' }}</span>
                            </span>
                        </p>
                        @endif
                        @if(!is_null($company->vat ?? null))
                        <p class="m-0 info-supplier">
                            <h4 class="font-weight-medium m-0">
                                Vat
                            </h4>
                            <span class="info-supplier">
                                <span>{{ $company->vat ?? '' }}</span>
                            </span>
                        </p>
                        @endif
                        @if(!is_null($company->bic ?? null))
                        <p class="m-0 info-supplier">
                            <h4 class="font-weight-medium m-0">
                                BIC
                            </h4>
                            <span class="info-supplier">
                                <span>{{ $company->bic ?? '' }}</span>
                            </span>
                        </p>
                        @endif
                        @if(!is_null($company->plus_spin ?? null))
                        <p class="m-0 info-supplier">
                            <h4 class="font-weight-medium m-0">
                                Plusgiro
                            </h4>
                            <span class="info-supplier">
                                <span>{{ $company->plus_spin ?? '' }}</span>
                            </span>
                        </p>
                        @endif
                    </td>
                    <td width="25%">
                        @if(!is_null($company->link ?? null))
                        <p class="m-0 info-supplier">
                            <h4 class="font-weight-medium m-0">
                                Webbplats
                            </h4>
                            <span class="info-supplier">
                                <span>{{ $company->link ?? '' }}</span>
                            </span>
                        </p>
                        @endif

                        <p class="m-0 info-supplier">
                            <h4 class="font-weight-medium m-0">
                                Företagets e-post
                            </h4>
                            <span class="info-supplier">
                                <span>{{ $company->email ?? '' }}</span>
                            </span>
                        </p>
                    </td>
                    <td width="25%">
                        @if(!is_null($company->bank ?? null))
                        <p class="m-0 info-supplier">
                            <h4 class="font-weight-medium m-0">
                                Bank
                            </h4>
                            <span class="info-supplier">
                                <span>{{ $company->bank ?? '' }}</span>
                            </span>
                        </p>
                        @endif
                        @if(!is_null($company->iban ?? null))
                        <p class="m-0 info-supplier">
                            <h4 class="font-weight-medium m-0">
                                Bankgiro
                            </h4>
                            <span class="info-supplier">
                                <span>{{ $company->iban ?? '' }}</span>
                            </span>
                        </p>
                        @endif
                        <p class="m-0 info-supplier">
                            <h4 class="font-weight-medium m-0">
                                Kontonummer
                            </h4>
                            <span class="info-supplier">
                                <span>{{ $company->account_number ?? '' }}</span>
                            </span>
                        </p>
                        @if(!is_null($company->iban_number ?? null))
                        <p class="m-0 info-supplier">
                            <h4 class="font-weight-medium m-0">
                                Iban nummer
                            </h4>
                            <span class="info-supplier">
                                <span>{{ $company->iban_number ?? '' }}</span>
                            </span>
                        </p>
                        @endif
                    </td>
                </tr>
            </table>
        </div>

        @foreach($invoicePages as $pageIndex => $pageRows)
            @php
                $pageNumber = $pageIndex + 1;
                $isLastPage = $pageNumber === $totalPages;
                $rowCount = count($pageRows);
                $usedHeight = $reservedContentHeight + ($rowCount * $rowHeight);
                $spacerPadding = max($minSpacerPadding, $availableHeight - $usedHeight + ($totalPages === 1 ? 66 : 0));
            @endphp
            <div class="invoice-page {{ $isLastPage ? '' : 'invoice-page-break' }}">
                <table class="table-main" width="100%" cellspacing="0" cellpadding="0">
                    <tbody>
                        <tr>
                            <td>
                                <table width="100%">
                                    <tr>
                                        <td width="65%">
                                            <div style="text-align: left;">
                                                <span class="m-0 faktura">
                                                    {{
                                                        $documentHeading ?? ($billing->state_id === 9
                                                            ? 'KREDIT FAKTURA'
                                                            : ($billing->payment_terms === '0 dagar netto' ? 'KONTANT FAKTURA' : 'FAKTURA'))
                                                    }}
                                                </span>
                                            </div>
                                        </td>
                                        <td width="35%">
                                            <div class="d-flex align-center mb-6 {{ ($company->logo ?? null) ? 'box-logo' : '' }}" style="margin-left: auto;">
                                                @if($company->logo ?? null)
                                                    <img src="{{ asset('storage/'.($company->logo ?? '')) }}" width="150" alt="logo-main">
                                                @else
                                                    <h1 style="margin: 0 !important;">{{ $company->company ?? '' }}</h1>
                                                    <div class="contract-details">
                                                        {{ $company->name ?? '' }} {{ $company->last_name ?? '' }} <br>
                                                        {{ $company->email ?? '' }}
                                                    </div>
                                                @endif
                                            </div>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                        <tr>
                            <td style="height: 16px;"></td>
                        </tr>
                        <tr>
                            <td>
                                <table width="100%">
                                    <tr>
                                        <td width="65%" class="data-from card-classic">
                                            <table width="100%">
                                                <tr class="font-weight-medium m-0 d-flex">
                                                    <td width="30%">
                                                        <h4 class="font-weight-medium m-0 d-flex title-classic">
                                                            Faktura nr:
                                                        </h4>
                                                    </td>
                                                    <td>
                                                        <h4 class="font-weight-medium m-0 d-flex title-classic">
                                                            {{ $billing->invoice_id }}
                                                        </h4>
                                                    </td>
                                                </tr>
                                                <tr>
                                                    <td width="30%">Leverantörer nr:</td>
                                                    <td>{{ $billing->supplier_id }}</td>
                                                </tr>
                                                <tr>
                                                    <td width="30%">Fakturadatum:</td>
                                                    <td>
                                                        <span>{{ $billing->invoice_date }}</span>
                                                    </td>
                                                </tr>
                                                <tr>
                                                    <td width="30%">Förfallodatum:</td>
                                                    <td>
                                                        <span>{{ $billing->due_date }}</span>
                                                    </td>
                                                </tr>
                                                <tr>
                                                    <td width="30%">Betalningsvillkor:</td>
                                                    <td>{{ $billing->payment_terms }}</td>
                                                </tr>
                                            </table>

                                            <p class="mt-20 m-0">{{ $billing->terms_and_conditions }}</p>
                                        </td>
                                        <td style="width: 16px;"></td>
                                        <td width="35%" class="data-from card-classic" style="vertical-align: top;">
                                            <h3 class="m-0 title-classic" style="text-align: right;">
                                                {{ $billing->supplier->user->userDetail->company }}
                                            </h3>
                                            <div style="text-align: right;" class="mt-5 number-invoice">
                                                <span class="number-invoice" style="line-height: 100%">
                                                    <p class="m-0">Org.nr. {{ $billing->supplier->user->userDetail->organization_number }}</p>
                                                    <p class="m-0">{{ $billing->supplier->user->userDetail->address }}</p>
                                                    <p class="m-0">{{ $billing->supplier->user->userDetail->postal_code }}, {{ $billing->supplier->user->userDetail->street }}</p>
                                                </span>
                                            </div>
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                        <!------------------------TABLE ITEMS--------------------->
                        <tr>
                            <td>
                                <table width="100%" class="table-items card-classic">
                                    <thead class="classic-items">
                                        <tr>
                                            @foreach($types as $key => $type)
                                            <td
                                                style="
                                                    text-align: {{ $key === 0 ? 'start' : 'right' }}!important;
                                                    width: {{ $type->type_id === 1 ? '40' : '15' }}%;
                                                    {{ $key === 0 ? 'padding-left' : 'padding-right' }}: 16px !important;
                                                    height: 48px !important;">
                                                {{ $type->name }}
                                            </td>
                                            @endforeach
                                            @if($billing->rabatt)
                                            <td
                                                style="
                                                    text-align: right!important;
                                                    width: 15%;
                                                    padding-right: 16px !important;
                                                    height: 48px !important;">
                                                Rabatt
                                            </td>
                                            @endif
                                        </tr>
                                    </thead>
                                    @foreach($pageRows as $row)
                                        <tr style="height: 48px !important;">
                                            @foreach($row as $column)
                                                @isset($column['id'])
                                                    @if($column['id'] < 5)
                                                    <td
                                                        style="
                                                            text-align: {{ $column['id'] === 1 ? 'start' : 'right' }}!important;
                                                            {{ $column['id'] === 1 ? 'padding-left' : 'padding-right' }}: 16px !important;
                                                            height: 48px !important;
                                                            border-bottom: 1px solid #E7E7E7;">
                                                        <span>
                                                            {{ ($column['id'] === 2 || $column['id'] === 3) ? formatCurrency($column['value']) : $column['value'] }}
                                                        </span>
                                                        @if($column['id'] === 3 || $column['id'] === 4)
                                                        <span>kr</span>
                                                        @endif
                                                    </td>
                                                    @elseif($column['id'] === 5 && $billing->rabatt)
                                                    <td
                                                        style="
                                                            text-align: right!important;
                                                            padding-right: 16px!important;
                                                            height: 48px !important;
                                                            border-bottom: 1px solid #E7E7E7;">
                                                        <span>{{ formatCurrency($column['value']) }} %</span>
                                                    </td>
                                                    @endif
                                                @else
                                                <td
                                                    colspan="{{ $billing->rabatt ? 5 : 4 }}"
                                                    style="
                                                        padding-left: 16px !important;
                                                        text-align: start !important;
                                                        height: 48px !important;
                                                        border-bottom: 1px solid #E7E7E7;">
                                                    <span>{{ $column['note'] }}</span>
                                                </td>
                                                @endisset
                                            @endforeach
                                        </tr>                                        
                                    @endforeach
                                    <!------------------------SUMMARY--------------------->
                                    <tr>
                                        <td colspan="{{ $billing->rabatt ? 5 : 4 }}" style="padding-top: {{ $isLastPage ? $spacerPadding : 102 }}px;">
                                            @if($isLastPage)
                                            <table width="100%" class="table-supplier">
                                                @if($totalPages !== 1)
                                                <tr>
                                                    <td width="100%" class="data-from page-number pb-0">
                                                        Sida {{ $pageNumber }} av {{ $totalPages }}
                                                    </td>
                                                </tr>
                                                @endif
                                                <tr>
                                                    <td width="100%" class="info-total data-from">
                                                        <table width="100%">
                                                            <tr>
                                                                <td width="70%" style="text-align: left;">
                                                                    Netto:
                                                                </td>
                                                                <td width="30%" class="numbers" style="text-align: right;">
                                                                    <span>{{ formatCurrency($billing->subtotal) }} kr</span>
                                                                </td>
                                                            </tr>
                                                            <tr>
                                                                <td style="text-align: left;">
                                                                    Moms {{ $billing->tax }}% (beräknad på {{ formatCurrency($billing->subtotal) }} kr):
                                                                </td>
                                                                <td class="numbers" style="text-align: right;">
                                                                    <span>{{ formatCurrency($billing->amount_tax) }} kr</span>
                                                                </td>
                                                            </tr>
                                                            @if($billing->discount > 0)
                                                            <tr>
                                                                <td style="text-align: left;">
                                                                    Preliminär skattereduktion {{ $billing->discount }}% av {{ formatCurrency($billing->subtotal) }} kr:
                                                                </td>
                                                                <td class="numbers" style="text-align: right;">
                                                                    <span>- {{ formatCurrency($billing->amount_discount) }} kr</span>
                                                                </td>
                                                            </tr>
                                                            @endif
                                                            <tr class="summary">
                                                                <td style="text-align: left;">
                                                                    <strong>
                                                                        @if($billing->state_id === 9)
                                                                            Krediterad belopp:
                                                                        @else
                                                                            Summa att betala:
                                                                        @endif
                                                                    </strong>
                                                                </td>
                                                                <td class="numbers" style="text-align: right;">
                                                                    <strong><span>{{ formatCurrency($billing->total) }} kr</span></strong>
                                                                </td>
                                                            </tr>
                                                        </table>
                                                    </td>
                                                </tr>
                                            </table>                                           
                                            @else
                                            <table width="100%" class="table-supplier">
                                                <tr>
                                                    <td width="100%" class="data-from page-number">
                                                        Sida {{ $pageNumber }} av {{ $totalPages }}
                                                    </td>
                                                </tr>
                                            </table>
                                            @endif
                                        </td>
                                    </tr>
                                </table>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        @endforeach

    </body>
</html>
