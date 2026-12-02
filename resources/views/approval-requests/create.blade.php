@extends('layouts.app')

@section('title', 'Buat Approval Request')

@section('content')
<div class="w-full max-w-full px-0">
    <div class="bg-white w-full max-w-full shadow-none rounded-none">
        <div class="p-2 max-w-full">
            <form id="approval-form" action="{{ route('approval-requests.store') }}" method="POST" enctype="multipart/form-data">
                @csrf
                @include('approval-requests._form', [
                    'mode' => 'create',
                    'defaultWorkflow' => $defaultWorkflow,
                    'previewRequestNumber' => $previewRequestNumber ?? '',
                    'submissionTypes' => $submissionTypes,
                    'itemTypes' => $itemTypes,
                    'procurementTypes' => $procurementTypes,
                    'itemCategories' => $itemCategories,
                ])
            </form>
        </div>
    </div>
</div>

<!-- Include Modal Form for Adding Items -->
@include('components.modals.form-master-items')

<!-- Include Helper Scripts -->
<script src="{{ asset('js/form-helpers.js') }}"></script>
<script src="{{ asset('js/autocomplete-suggestions.js') }}"></script>
<!-- Kompresi PDF di browser (Ghostscript WASM, aset lokal via Vite) -->
@vite('resources/js/pdf-compressor.js')
@endsection
