@extends('admin.app')

@section('title', 'OpenCMU Dispatch')

@section('content')
  <div class="card border-blue-bottom">
    <div class="content">
      <div class="table-responsive">
        <table class="table table-striped">
          <thead>
            <tr>
              <th scope="col">Flight</th>
              <th scope="col">Route</th>
              <th scope="col">Aircraft</th>
              <th scope="col">OUT (UTC)</th>
              <th scope="col">Source</th>
            </tr>
          </thead>
          <tbody>
            @forelse ($reports as $report)
              <tr data-flight-id="{{ $report->flight_id }}">
                <td>{{ $report->flight_ident }}</td>
                <td>{{ $report->departure }} → {{ $report->arrival }}</td>
                <td>{{ $report->aircraft_registration }}</td>
                <td><time datetime="{{ str_replace(' ', 'T', $report->observed_at) }}Z">{{ $report->observed_at }}</time></td>
                <td>Hoppie PEEK · {{ $report->sender }}</td>
              </tr>
            @empty
              <tr><td colspan="5">No OUT reports received.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
      {{ $reports->links() }}
    </div>
  </div>
@endsection
