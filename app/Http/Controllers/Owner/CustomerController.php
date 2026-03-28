<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use Illuminate\Http\Request;

class CustomerController extends Controller
{
    public function index(Request $request)
    {
        $query = $this->buildListQuery($request);

        if ($request->wantsJson()) {
            return response()->json($query->latest()->take(10)->get());
        }

        $customers = $query->latest()->paginate(20)->withQueryString();
        $services = \App\Models\Service::query()->where('shop_id', auth()->user()->shop_id)->where('is_active', true)->get(['id', 'name']);
        
        return \Inertia\Inertia::render('Owner/Customers/Index', [
            'customers' => $customers,
            'services' => $services,
            'filters' => $request->only(['search', 'service_id'])
        ]);
    }

    private function buildListQuery(Request $request)
    {
        $query = Customer::where('shop_id', auth()->user()->shop_id);
        
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        if ($request->filled('service_id')) {
            $query->whereHas('appointments.services', function ($q) use ($request) {
                $q->where('services.id', $request->service_id);
            });
        }

        return $query;
    }

    public function export(Request $request)
    {
        $query = $this->buildListQuery($request);
        $customers = $query->withCount('appointments')->withSum('appointments', 'total_price')->get();

        $filename = "clients-" . date('Y-m-d') . ".xls";

        $headers = [
            "Content-Type"        => "application/vnd.ms-excel",
            "Content-Disposition" => "attachment; filename=$filename",
            "Pragma"              => "no-cache",
            "Cache-Control"       => "must-revalidate, post-check=0, pre-check=0",
            "Expires"             => "0"
        ];

        $callback = function() use($customers) {
            $output = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
            $output .= '<?mso-application progid="Excel.Sheet"?>' . "\n";
            $output .= '<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet"' . "\n";
            $output .= ' xmlns:o="urn:schemas-microsoft-com:office:office"' . "\n";
            $output .= ' xmlns:x="urn:schemas-microsoft-com:office:excel"' . "\n";
            $output .= ' xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"' . "\n";
            $output .= ' xmlns:html="http://www.w3.org/TR/REC-html40">' . "\n";
            $output .= ' <Styles>' . "\n";
            $output .= '  <Style ss:ID="s62"><Font ss:Bold="1"/></Style>' . "\n";
            $output .= ' </Styles>' . "\n";
            $output .= ' <Worksheet ss:Name="Clients">' . "\n";
            $output .= '  <Table>' . "\n";
            
            // Headers
            $output .= '   <Row ss:StyleID="s62">' . "\n";
            foreach (['Nom', 'Téléphone', 'Notes', 'Nombre de RDV', 'Dernière visite', 'Total dépensé'] as $h) {
                $output .= '    <Cell><Data ss:Type="String">' . htmlspecialchars($h) . '</Data></Cell>' . "\n";
            }
            $output .= '   </Row>' . "\n";

            // Data
            foreach ($customers as $client) {
                $output .= '   <Row>' . "\n";
                $output .= '    <Cell><Data ss:Type="String">' . htmlspecialchars($client->name) . '</Data></Cell>' . "\n";
                $output .= '    <Cell><Data ss:Type="String">' . htmlspecialchars($client->phone ?? '-') . '</Data></Cell>' . "\n";
                $output .= '    <Cell><Data ss:Type="String">' . htmlspecialchars($client->notes ?? '-') . '</Data></Cell>' . "\n";
                $output .= '    <Cell><Data ss:Type="Number">' . $client->appointments_count . '</Data></Cell>' . "\n";
                $output .= '    <Cell><Data ss:Type="String">' . ($client->last_visit_at ? $client->last_visit_at->format('Y-m-d') : '-') . '</Data></Cell>' . "\n";
                $output .= '    <Cell><Data ss:Type="Number">' . ($client->appointments_sum_total_price ?? 0) . '</Data></Cell>' . "\n";
                $output .= '   </Row>' . "\n";
            }

            $output .= '  </Table>' . "\n";
            $output .= ' </Worksheet>' . "\n";
            $output .= '</Workbook>';
            
            echo $output;
        };

        return response()->stream($callback, 200, $headers);
    }

    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:20',
            'notes' => 'nullable|string',
        ]);

        $customer = Customer::create([
            'shop_id' => auth()->user()->shop_id,
            'name' => $request->name,
            'phone' => $request->phone,
            'notes' => $request->notes,
        ]);

        if ($request->wantsJson()) {
            return response()->json(['message' => 'Customer created successfully.', 'customer' => $customer]);
        }

        return back()->with('success', 'Customer created successfully.');
    }

    public function show(Customer $customer)
    {
        if ($customer->shop_id !== auth()->user()->shop_id) {
            abort(403);
        }

        $history = $customer->appointments()
            ->with(['barber:id,name', 'services:id,name,price'])
            ->latest('start_time')
            ->get()
            ->map(function ($appointment) {
                return [
                    'id' => $appointment->id,
                    'date' => $appointment->start_time->format('Y-m-d H:i'),
                    'barber_name' => $appointment->barber->name ?? '-',
                    'status' => $appointment->status,
                    'payment_status' => $appointment->payment_status,
                    'total_price' => $appointment->total_price,
                    'services' => $appointment->services->pluck('name')->implode(', ')
                ];
            });

        return response()->json([
            'customer' => $customer,
            'history' => $history
        ]);
    }

    public function update(Request $request, Customer $customer)
    {
        if ($customer->shop_id !== auth()->user()->shop_id) {
            abort(403);
        }

        $request->validate([
            'name' => 'required|string|max:255',
            'phone' => 'nullable|string|max:20',
            'notes' => 'nullable|string',
        ]);

        $customer->update($request->only('name', 'phone', 'notes'));

        if ($request->wantsJson()) {
            return response()->json(['message' => 'Customer updated successfully.', 'customer' => $customer]);
        }

        return back()->with('success', 'Customer updated successfully.');
    }

    public function destroy(Customer $customer)
    {
        if ($customer->shop_id !== auth()->user()->shop_id) {
            abort(403);
        }

        $customer->delete();

        if (request()->wantsJson()) {
            return response()->json(['message' => 'Customer deleted successfully.']);
        }

        return back()->with('success', 'Customer deleted successfully.');
    }
}
