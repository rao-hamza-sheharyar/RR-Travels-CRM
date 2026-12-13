@php
    $terms = config('document_terms');
@endphp

<section class="document-terms">
    <h2>Terms &amp; Conditions</h2>
    <p class="terms-intro">{{ $terms['intro'] }}</p>
    <p class="terms-notice">{{ $terms['notice'] }}</p>
    <ol>
        @foreach($terms['items'] as $item)
            <li>
                @if(! empty($item['title']))
                    <strong>{{ $item['title'] }}:</strong>
                @endif
                {{ $item['body'] }}
            </li>
        @endforeach
    </ol>
    <p class="terms-complete">
        <strong>We advise you to read our complete terms and conditions mentioned at</strong><br>
        <a href="{{ $terms['complete_terms_url'] }}" target="_blank" rel="noreferrer">View Terms &amp; Conditions</a>
        <br><span>{{ $terms['complete_terms_url'] }}</span>
    </p>
</section>
