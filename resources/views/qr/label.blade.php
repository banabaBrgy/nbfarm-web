@extends('layouts.sidebar')

@section('title', 'Print label')
@section('page-label', 'Print label')

@push('styles')
<link rel="stylesheet" href="{{ versioned_asset('css/qr-print.css') }}">
<link rel="stylesheet" href="{{ versioned_asset('css/qr-generate.css') }}">
@endpush

@section('content')
@php
    $role = \App\Models\User::routeRole();
    $copies = max(1, min(50, (int) ($copies ?? 1)));
    $records = isset($records) ? collect($records) : collect([$record]);
    $family = (bool) ($family ?? false);
@endphp

<div class="batch-label-page">
    <div class="batch-label-toolbar no-print">
        <a href="{{ route($role.'.qr.create', array_filter(['record' => $records->first()?->id])) }}" class="qr-back">
            <i class="fas fa-arrow-left"></i>
            Back
        </a>
        <button type="button" class="qr-btn qr-btn-print" onclick="window.print()">
            <i class="fas fa-print"></i>
            Print {{ $family ? $records->count().' labels' : $copies.' '.($copies === 1 ? 'copy' : 'copies') }}
        </button>
    </div>

    @foreach($records as $labelRecord)
        @foreach(range(1, $family ? 1 : $copies) as $copy)
            <article class="batch-label">
                <div class="batch-label-brand">
                    <i class="fas fa-leaf" aria-hidden="true"></i>
                    NB Poultry Farm
                    @if($labelRecord->isParent())
                        · Batch
                    @elseif($labelRecord->isChild())
                        · Tray
                    @endif
                </div>

                <div class="batch-label-body">
                    <div class="batch-label-image">
                        {!! QrCode::size(720)->margin(1)->generate($labelRecord->qr_code) !!}
                    </div>
                    <p class="batch-label-code">{{ $labelRecord->qr_code }}</p>

                    <dl class="batch-label-meta">
                        <div>
                            <dt>Batch</dt>
                            <dd>{{ $labelRecord->batch_id }}</dd>
                        </div>
                        <div>
                            <dt>Size</dt>
                            <dd>
                                <span class="qr-size qr-size-{{ \Illuminate\Support\Str::slug($labelRecord->egg_size) }}">{{ $labelRecord->egg_size }}</span>
                            </dd>
                        </div>
                        <div>
                            <dt>Each scan</dt>
                            <dd>{{ number_format($labelRecord->tray_count) }} trays</dd>
                        </div>
                        <div class="batch-label-meta-wide">
                            <dt>Quantity</dt>
                            <dd>{{ number_format($labelRecord->isChild() ? $labelRecord->eggCount() : $labelRecord->eggCount()) }} eggs</dd>
                        </div>
                    </dl>
                </div>
            </article>
        @endforeach
    @endforeach
</div>

@if(request()->boolean('print'))
<script>
    window.addEventListener('load', function () {
        window.print();
    });
</script>
@endif
@endsection
