<?php

namespace App\Http\Controllers\Owner;

use App\Http\Controllers\Controller;
use App\Models\Bill;
use Illuminate\Http\Request;
use Inertia\Inertia;

class BillController extends Controller
{
    public function index(Request $request)
    {
        $query = $this->buildListQuery($request);
        $bills = $query->latest('date')->latest('id')->paginate(20)->withQueryString();

        return Inertia::render('Owner/Bills/Index', [
            'bills' => $bills,
            'filters' => $request->only(['start_date', 'end_date', 'type'])
        ]);
    }

    private function buildListQuery(Request $request)
    {
        $query = Bill::where('shop_id', auth()->user()->shop_id);

        if ($request->filled('start_date')) {
            $query->where('date', '>=', $request->start_date);
        }

        if ($request->filled('end_date')) {
            $query->where('date', '<=', $request->end_date);
        }

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }

        return $query;
    }

    public function export(Request $request)
    {
        $query = $this->buildListQuery($request);
        $bills = $query->latest('date')->get();

        $filename = "charges-" . date('Y-m-d') . ".xls";

        $headers = [
            "Content-Type"        => "application/vnd.ms-excel",
            "Content-Disposition" => "attachment; filename=$filename",
            "Pragma"              => "no-cache",
            "Cache-Control"       => "must-revalidate, post-check=0, pre-check=0",
            "Expires"             => "0"
        ];

        $callback = function() use($bills) {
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
            $output .= ' <Worksheet ss:Name="Charges">' . "\n";
            $output .= '  <Table>' . "\n";
            
            // Headers
            $output .= '   <Row ss:StyleID="s62">' . "\n";
            foreach (['Date', 'Type', 'Montant', 'Note'] as $h) {
                $output .= '    <Cell><Data ss:Type="String">' . htmlspecialchars($h) . '</Data></Cell>' . "\n";
            }
            $output .= '   </Row>' . "\n";

            // Data
            foreach ($bills as $b) {
                $output .= '   <Row>' . "\n";
                $output .= '    <Cell><Data ss:Type="String">' . htmlspecialchars($b->date instanceof \DateTime ? $b->date->format('Y-m-d') : $b->date) . '</Data></Cell>' . "\n";
                $output .= '    <Cell><Data ss:Type="String">' . htmlspecialchars($b->type) . '</Data></Cell>' . "\n";
                $output .= '    <Cell><Data ss:Type="Number">' . $b->amount . '</Data></Cell>' . "\n";
                $output .= '    <Cell><Data ss:Type="String">' . htmlspecialchars($b->note ?? '-') . '</Data></Cell>' . "\n";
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
            'amount' => 'required|numeric|min:0',
            'date' => 'required|date',
            'type' => 'required|string|max:255',
            'note' => 'nullable|string',
        ]);

        $bill = Bill::create([
            'shop_id' => auth()->user()->shop_id,
            'amount' => $request->amount,
            'date' => $request->date,
            'type' => $request->type,
            'note' => $request->note,
        ]);

        if ($request->wantsJson()) {
            return response()->json(['message' => 'Bill added successfully.', 'bill' => $bill]);
        }

        return back()->with('success', 'Bill added successfully.');
    }

    public function destroy(Bill $bill)
    {
        if ($bill->shop_id !== auth()->user()->shop_id) {
            abort(403);
        }

        $bill->delete();

        if (request()->wantsJson()) {
            return response()->json(['message' => 'Bill deleted successfully.']);
        }

        return back()->with('success', 'Bill deleted successfully.');
    }
}
