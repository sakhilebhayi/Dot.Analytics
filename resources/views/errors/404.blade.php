<x-public-layout title="Page not found" :noindex="true">
    <div class="wrap notfound">
        <h1>That page is not in the library.</h1>
        <p class="lede">The address may have changed, or we may never have held it. Search for what you wanted, or start from the industries.</p>
        <div class="search-pill"><x-dot.search :page="true" id="q-404" name="q" :action="route('intel.find')" label="Search the library" placeholder="Search, or ask a question" autocomplete="off" maxlength="160" :form-attributes="['aria-label' => 'Search for what you were looking for']" /></div>
        <p class="btn-row"><a class="btn quiet" href="{{ route('intel.home') }}">Go to the front page</a><a class="btn quiet" href="{{ route('intel.industries') }}">Industries</a></p>
    </div>
</x-public-layout>
