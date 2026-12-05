@php
    $preview = is_array($preview ?? null) ? $preview : [];
@endphp

<div style="display: grid; gap: 0.75rem;">
    <p>
        {{ $preview['valid'] ?? 0 }} ready to create,
        {{ $preview['invalid'] ?? 0 }} invalid,
        {{ $preview['duplicate'] ?? 0 }} duplicates,
        {{ $preview['duplicate_trashed'] ?? 0 }} duplicates in the trash.
        Nothing has been written yet.
    </p>

    @if (($preview['issues'] ?? []) !== [])
        <ul>
            @foreach ($preview['issues'] as $issue)
                <li>Row {{ $issue['row'] }}: {{ $issue['message'] }}</li>
            @endforeach
        </ul>
    @endif

    @if (($preview['sample'] ?? []) !== [])
        <table>
            <thead>
                <tr>
                    <th>Row</th>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Phone</th>
                    <th>Result</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($preview['sample'] as $row)
                    <tr>
                        <td>{{ $row['row'] }}</td>
                        <td>{{ $row['name'] }}</td>
                        <td>{{ $row['email'] }}</td>
                        <td>{{ $row['phone'] }}</td>
                        <td>{{ $row['result'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</div>
