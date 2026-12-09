@extends('layouts.spices_master')

@section('content-header')
<div class="container-fluid">
    <h1 class="m-0">{{ $title }}</h1>
    <small>From the BC plans of packed items, down to butchery meat and dry materials. Stock is not deducted.</small>
</div>
@endsection

@section('content')
@include('combined._demand', ['date' => $date, 'chopping' => false])
@endsection
