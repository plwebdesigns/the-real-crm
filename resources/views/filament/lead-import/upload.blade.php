<div style="display: grid; gap: 1.25rem; max-width: 40rem;">
    <p>
        Upload a UTF-8 CSV, up to 10 MB and 10,000 leads. Excel workbooks need to be saved as CSV first.
        The file stays on the private disk. Nothing is written to leads until you confirm the preview.
    </p>

    <p>
        Sample files:
        <a href="{{ route('filament.app.lead-imports.samples', ['sample' => 'the-real-crm-leads.csv']) }}">The Real CRM</a>,
        <a href="{{ route('filament.app.lead-imports.samples', ['sample' => 'follow-up-boss-all-columns-sample.csv']) }}">Follow Up Boss</a>,
        <a href="{{ route('filament.app.lead-imports.samples', ['sample' => 'boldtrail-kvcore-sample.csv']) }}">BoldTrail / kvCORE</a>.
        Vendor docs:
        <a href="https://help.followupboss.com/hc/en-us/articles/360015269133-Export-Contacts-to-a-Spreadsheet">Follow Up Boss export</a>
        and
        <a href="https://help.insiderealestate.com/en/articles/3330181-boldtrail-importing-exporting-your-contacts">BoldTrail import and export</a>.
    </p>

    @if ($errors->any())
        <ul>
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif

    <form method="POST" action="{{ route('filament.app.lead-imports.store') }}" enctype="multipart/form-data" style="display: grid; gap: 0.75rem;">
        @csrf

        @if ($this->offices !== [])
            <label>
                Office
                <select name="location_id" required>
                    <option value="">Choose an office</option>
                    @foreach ($this->offices as $id => $name)
                        <option value="{{ $id }}" @selected((string) old('location_id') === (string) $id)>{{ $name }}</option>
                    @endforeach
                </select>
            </label>
        @endif

        <label>
            CSV file
            <input type="file" name="file" accept=".csv,text/csv" required>
        </label>

        <label>
            Delimiter
            <select name="delimiter">
                <option value="auto">Detect automatically</option>
                <option value="comma">Comma</option>
                <option value="semicolon">Semicolon</option>
                <option value="tab">Tab</option>
            </select>
        </label>

        <button type="submit">Upload and map columns</button>
    </form>

    <p>
        <a href="{{ \App\Filament\Resources\LeadImports\LeadImportResource::getUrl(isAbsolute: false) }}">Import history</a>
    </p>
</div>
