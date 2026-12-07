@extends('layouts.auth', ['title' => __('business.contacts')])

@section('content')
    <section style="padding: 24px; background: #fff; border: 1px solid #d4ddea; border-radius: 16px;">
        <h1>{{ __('business.contacts') }}</h1>
        @include('partials.business-details')
        <p style="margin-top: 24px;"><a href="{{ url('/') }}">{{ __('business.home') }}</a></p>
    </section>
@endsection
