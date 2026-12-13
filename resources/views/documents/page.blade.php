{{-- Document officiel EVC : page complète (aperçu écran ou rendu PDF par dompdf). --}}
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>{{ $title }}</title>
<style>
@page { size: A4 {{ $landscape ? 'landscape' : 'portrait' }}; margin: 0; }
@font-face { font-family: 'Lora'; src: url('{{ $asset('fonts/Lora-Regular.ttf') }}') format('truetype'); font-weight: normal; font-style: normal; }
@font-face { font-family: 'Lora'; src: url('{{ $asset('fonts/Lora-Italic.ttf') }}') format('truetype'); font-weight: normal; font-style: italic; }
@font-face { font-family: 'Lora'; src: url('{{ $asset('fonts/Lora-Bold.ttf') }}') format('truetype'); font-weight: bold; font-style: normal; }
@font-face { font-family: 'Lora'; src: url('{{ $asset('fonts/Lora-BoldItalic.ttf') }}') format('truetype'); font-weight: bold; font-style: italic; }
@font-face { font-family: 'Libre Baskerville'; src: url('{{ $asset('fonts/LibreBaskerville-Regular.ttf') }}') format('truetype'); font-weight: normal; font-style: normal; }
html, body { margin: 0; padding: 0; }
@if ($pdf)
.dp.l { height: 209.6mm; } .dp.p { height: 296.6mm; }
@else
body { background: {{ $embed ? '#fff' : '#e9e4d8' }}; }
.sheet { {{ $embed ? 'margin:0!important;box-shadow:none!important;' : '' }} width: {{ $landscape ? '297mm' : '210mm' }}; margin: 24px auto; box-shadow: 0 10px 40px rgba(15,29,61,.18); }
.bar { position: sticky; top: 0; z-index: 5; background: #0f1d3d; color: #fff; font: 14px/1.4 system-ui, sans-serif; padding: 10px 18px; display: flex; gap: 12px; align-items: center; justify-content: center; }
.bar button { font: inherit; background: #c9a24a; color: #0f1d3d; border: 0; border-radius: 8px; padding: 7px 14px; font-weight: 600; cursor: pointer; }
@media print { body { background: none; } .sheet { margin: 0; box-shadow: none; } .bar { display: none; } }
@endif
</style>
@include('documents.partials.styles')
@if ($pdf)
{{-- Interligne « normal » de Lora dans les navigateurs (hhea) : dompdf utiliserait 1.2. --}}
<style>body { line-height: 1.28; }</style>
@endif
</head>
<body>
@unless ($pdf || $embed)
    <div class="bar">{{ $title }} @if ($ctx['specimen']) — aperçu de travail, non valable @endif <button type="button" onclick="window.print()">Imprimer</button></div>
@endunless
<div class="sheet{{ ($fit ?? 0) ? ' fit'.$fit : '' }}">@include('documents.'.$ctx['type'], ['c' => $ctx, 'asset' => $asset])</div>
</body>
</html>
