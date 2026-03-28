<?php

namespace App\Http\Controllers\Barber;

use App\Http\Controllers\Controller;
use App\Models\BarberPayout;
use Illuminate\Http\Request;
use Inertia\Inertia;

class BarberPayoutController extends Controller
{
    public function index(Request $request)
    {
        $query = $this->buildListQuery($request);
        $payouts = $query->latest('date')->latest('id')->paginate(15)->withQueryString();
        $totalEarned = (clone $query)->sum('amount');

        return Inertia::render('Barber/Payouts/Index', [
            'payouts' => $payouts,
            'totalEarned' => (float)$totalEarned,
            'filters' => $request->only(['start_date', 'end_date'])
        ]);
    }

    private function buildListQuery(Request $request)
    {
        $query = BarberPayout::where('barber_id', auth()->id());

        if ($request->filled('start_date')) {
            $query->where('date', '>=', $request->start_date);
        }

        if ($request->filled('end_date')) {
            $query->where('date', '<=', $request->end_date);
        }

        return $query;
    }

    public function export(Request $request)
    {
        $query = $this->buildListQuery($request);
        $payouts = $query->latest('date')->get();

        $filename = "mes-paiements-" . date('Y-m-d') . ".xls";

        $headers = [
            "Content-Type"        => "application/vnd.ms-excel",
            "Content-Disposition" => "attachment; filename=$filename",
            "Pragma"              => "no-cache",
            "Cache-Control"       => "must-revalidate, post-check=0, pre-check=0",
            "Expires"             => "0"
        ];

        $callback = function() use($payouts) {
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
            $output .= ' <Worksheet ss:Name="MesPaiements">' . "\n";
            $output .= '  <Table>' . "\n";
            
            // Headers
            $output .= '   <Row ss:StyleID="s62">' . "\n";
            foreach (['Date', 'Montant', 'Note'] as $h) {
                $output .= '    <Cell><Data ss:Type="String">' . htmlspecialchars($h) . '</Data></Cell>' . "\n";
            }
            $output .= '   </Row>' . "\n";

            // Data
            foreach ($payouts as $p) {
                $output .= '   <Row>' . "\n";
                $output .= '    <Cell><Data ss:Type="String">' . htmlspecialchars($p->date->format('Y-m-d')) . '</Data></Cell>' . "\n";
                $output .= '    <Cell><Data ss:Type="Number">' . $p->amount . '</Data></Cell>' . "\n";
                $output .= '    <Cell><Data ss:Type="String">' . htmlspecialchars($p->note ?? '-') . '</Data></Cell>' . "\n";
                $output .= '   </Row>' . "\n";
            }

            $output .= '  </Table>' . "\n";
            $output .= ' </Worksheet>' . "\n";
            $output .= '</Workbook>';
            
            echo $output;
        };

        return response()->stream($callback, 200, $headers);
    }
}
