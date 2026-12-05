<?php

namespace App\Http\Controllers\Hrm;
use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\CoaSetup;
use App\Models\coa_setups;
use App\Models\User;
use App\Models\Role;
use App\Models\Staff;
use App\Models\Category;
use App\Http\Controllers\Controller;
use App\Services\ActionButtons\ActionButtons;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Yajra\DataTables\Facades\DataTables;

class StaffPaymentController extends Controller
{
    /**
     * Display a listing of the resource.
     */
 public function index()
    {

        if (request()->ajax()) {
            $model = DB::table('hrm_payments as pmnt')
                ->leftJoin('coa_setups as c', 'c.id', '=', 'pmnt.payment_head_id')
                ->leftJoin('staff as stf', 'stf.id', '=', 'pmnt.employee_id')
                ->select(
                    'pmnt.id',
                    'c.head_name',
                    'stf.name as staff_name',
                    'pmnt.payment_month',
                    'pmnt.payment_year',
                    'pmnt.payment_amount',
                    'pmnt.payment_date',
                    'pmnt.status',
                    'pmnt.remarks'
                )->orderBy('id','desc');

            return DataTables::of($model)
    
                ->editColumn('payment_month', function ($row) {
                
                    return date('F', mktime(0, 0, 0, $row->payment_month, 1));
                })

                ->editColumn('payment_date', function ($row) {
                    return date('d M, Y', strtotime($row->payment_date));
                })

                ->editColumn('payment_amount', function ($row) {
                    return number_format($row->payment_amount, 2);
                })

                ->editColumn('status', function ($row) {
                    if ($row->status == 'Payment') {
                        return '<span class="badge bg-info">Payment</span>';
                    }

                    return '<span class="badge bg-success">Advance</span>';
                })

                ->addColumn('actions', function ($row) {
                    $btn = '';

                    if(auth()->user()->can('admin.staff-payment.show')){
                        $btn .= '<a href="'.route('admin.staff-payment.show',$row->id).'"
                            class="btn btn-sm btn-primary">
                            <i class="fas fa-eye"></i>
                        </a>';
                    }

                    if(auth()->user()->can('admin.staff-payment.edit')){
                        $btn .= '<a href="'.route('admin.staff-payment.edit',$row->id).'"
                            class="btn btn-sm btn-warning">
                            <i class="fas fa-edit"></i>
                        </a>';
                    }

                    if(auth()->user()->can('admin.staff-payment.destroy')){
                        $btn .= '<button
                            class="btn btn-sm btn-danger link-delete"
                            data-url="'.route('admin.staff-payment.destroy',$row->id).'">
                            <i class="fas fa-trash"></i>
                        </button>';
                    }

                    return '<div class="btn-group">'.$btn.'</div>';
                })

                ->rawColumns([
                    'status',
                    'actions'
                ])

                ->make(true);
        }

        return view('hrm.staff-payment.index');
    }

   
    public function create()
    {
        $coas = DB::table('coa_setups')
            ->where('parent_id', 4)
            ->orderBy('head_name')
            ->get();

        $staffs = DB::table('staff')->orderBy('name')->get();

        // 1) Working hours = hrm_employee_attendances.worked_hours (employee wise total)
        $workedHours = DB::table('hrm_employee_attendances')
            ->select('employee_id', DB::raw('SUM(COALESCE(worked_hours,0)) AS total_hours'))
            ->groupBy('employee_id')
            ->pluck('total_hours', 'employee_id');

        // 2) Transport = hrm_expense.expense_amount where expense_head_id = 313 (employee wise)
        $transports = DB::table('hrm_expense')
            ->where('expense_head_id', 313)
            ->select('employee_id', DB::raw('SUM(COALESCE(expense_amount,0)) AS total_transport'))
            ->groupBy('employee_id')
            ->pluck('total_transport', 'employee_id');

        // 3a) Loan outstanding = loan_amount - total_installments (employee wise)
        $loans = DB::table('hrm_employee_loan')
            ->select(
                'employee_id',
                DB::raw('SUM(COALESCE(loan_amount,0)) - SUM(COALESCE(total_installments,0)) AS loan_outstanding')
            )
            ->groupBy('employee_id')
            ->pluck('loan_outstanding', 'employee_id');

        // 3b) Advance outstanding = total Advance given - total deducted so far
        $advances = DB::table('hrm_payments')
            ->select(
                'employee_id',
                DB::raw("SUM(CASE WHEN status = 'Advance' THEN payment_amount ELSE 0 END) - SUM(COALESCE(advance_deduction,0)) AS outstanding")
            )
            ->groupBy('employee_id')
            ->pluck('outstanding', 'employee_id');

        return view('hrm.staff-payment.create', compact(
            'coas', 'staffs', 'workedHours', 'transports', 'loans', 'advances'
        ));
    }

    public function store(Request $request)
    {
      
        $request->validate([
            'payment_head_id'   => 'required',
            'employee_id'       => 'required',
            'payment_month'     => 'required|integer|between:1,12',
            'payment_year'      => 'required|digits:4',
            'hours'             => 'required|numeric|min:0',
            'hour_rate'         => 'required|numeric|min:0',
            'transport_amount'  => 'nullable|numeric|min:0',
            'advance_deduction' => 'nullable|numeric|min:0',
            'payment_date'      => 'required|date',
            'remarks'           => 'nullable|string',
        ]);

        $staff = Staff::find($request->employee_id);
        if($request->advance_deduction == 0){
             $paid = $staff->deducted + $request->advance_deduction;

                $staff->update([
                    'worked_hours'   => $request->hours,
                    'others'         => $request->transport_amount,
                    'deducted'       => $paid,
                    'total_salary'   => $paid + $request->payment_amount,
                    'pending_amount' => $request->payment_amount,
                    'loan'   => $staff->loan - $request->advance_deduction,
                ]);
            return redirect()
            ->route('admin.staff-payment.index')
            ->withSuccessMessage('Payment Updated successfully.');
                    // return redirect()->back()->withErrors('Ops! Payment Amount is 0 !');
                }

            if ($staff) {

                $paid = $staff->deducted + $request->advance_deduction;

                $staff->update([
                    'worked_hours'   => $request->hours,
                    'others'         => $request->transport_amount,
                    'deducted'       => $paid,
                    'total_salary'   => $paid + $request->payment_amount,
                    'pending_amount' => $request->payment_amount,
                    'loan'   => $staff->loan - $request->advance_deduction,
                ]);

                DB::table('hrm_employee_loan')->insert([
                    'employee_id'   => $request->employee_id,
                    'payroll_month' => $request->payment_month,
                    'payroll_year'  => $request->payment_year,
                    'loan_amount'        => 0,
                    'status'             =>'Approved',
                    'installment_amount'        => $request->advance_deduction,
                    'total_installments'        => 0,
                    'loan_date'  => $request->payment_date,
                    'created_by'    => auth()->id(),
                    'created_at'    => now(),
                    'updated_at'    => now(),
                ]);

                if($staff->pending_amount==0){
                 $staff->update([
                    'worked_hours'   => 0,
                    'others'         => 0,
                    'deducted'       => 0,
                    'total_salary'   => 0,
                    'pending_amount' => 0,
                    'loan'   => 0,
                ]);

                }
            }

        // Server side calculation (JS er upor bharosha na kore)
        $basic     = $request->hours * $request->hour_rate;
        $transport = (float) $request->transport_amount;
        $gross     = $basic + $transport;

        $outstanding = (float) DB::table('hrm_payments')
            ->where('employee_id', $request->employee_id)
            ->selectRaw("SUM(CASE WHEN status = 'Advance' THEN payment_amount ELSE 0 END) - SUM(COALESCE(advance_deduction,0)) AS o")
            ->value('o');

        $deduction = min((float) $request->advance_deduction, max($outstanding, 0), $gross);
        $net       = $gross - $deduction;

        $id = DB::table('hrm_payments')->insertGetId([
            'payment_head_id'   => $request->payment_head_id,
            'employee_id'       => $request->employee_id,
            'payment_month'     => $request->payment_month,
            'payment_year'      => $request->payment_year,
            'hours'             => $request->hours,
            'hour_rate'         => $request->hour_rate,
            'transport_amount'  => $transport,
            'gross_amount'      => $gross,
            'advance_deduction' => $deduction,
            'payment_amount'    => $net,          // Net payable
            'payment_date'      => $request->payment_date,
            'remarks'           => $request->remarks,
            'status'            => 'Payment',
            'created_by'        => auth()->id(),
            'created_at'        => now(),
            'updated_at'        => now(),
        ]);

        if ($request->print == 1) {
            return redirect()->route('admin.staff-payment.slip', $id);
        }

        return redirect()
            ->route('admin.staff-payment.index')
            ->withSuccessMessage('Payment added successfully.');
    }

    public function slip($id)
    {
        // use App\Models\Staff; use App\Models\User; use App\Models\Category; (tomar namespace onujayi)
        $payment = DB::table('hrm_payments')->where('id', $id)->first();

        $staff      = Staff::find($payment->employee_id);
        $user       = $staff->user_id ? User::find($staff->user_id) : null;
        $department = $staff->department_id ? Category::find($staff->department_id) : null;

        // Oi mashe koy din kaj korse
        $workingDays = DB::table('hrm_employee_attendances')
            ->where('employee_id', $staff->id)
            ->whereNotNull('check_out')
            ->whereYear('attendance_date', $payment->payment_year)
            ->whereMonth('attendance_date', $payment->payment_month)
            ->count();

        // Ei payment-er por advance-er baki balance
        $remainingAdvance = (float) DB::table('hrm_payments')
            ->where('employee_id', $staff->id)
            ->selectRaw("SUM(CASE WHEN status = 'Advance' THEN payment_amount ELSE 0 END) - SUM(COALESCE(advance_deduction,0)) AS o")
            ->value('o');

        return view('hrm.staff-payment.slip', compact(
            'payment', 'staff', 'user', 'department', 'workingDays', 'remainingAdvance'
        ));
    }

    public function edit($id)
    {
        $payment=DB::table('hrm_payments')->find($id);

        $coas = DB::table('coa_setups')
            ->where('parent_id', 4)
            ->orderBy('head_name')
            ->get();
        $staffs = DB::table('staff')
                 ->get();

        return view('hrm.staff-payment.edit', compact('payment', 'coas','staffs'));
    }

    public function update(Request $request, $id)
    {
        $request->validate([
            'payment_head_id'   => 'required',
            'payment_month' => 'required|integer|between:1,12',
            'payment_year'  => 'required|digits:4',
            'payment_amount'        => 'required|numeric|min:0',
            'payment_date'  => 'required|date',
            'status'        => 'nullable|string',
            'remarks'       => 'nullable|string|max:1000',
        ]);
      
        DB::table('hrm_payments')
            ->where('id', $id)
            ->update([
                'employee_id'   => $request->employee_id,
                'payment_head_id'   => $request->payment_head_id,
                'payment_month' => $request->payment_month,
                'payment_year'  => $request->payment_year,
                'hours'   => $request->hours,
                'hour_rate'   => $request->hour_rate,
                'payment_amount'   => $request->payment_amount,
                'payment_date'  => $request->payment_date,
                'remarks'       => $request->remarks,
                'status'        => $request->status,
                'updated_by'    => auth()->id(),
                'updated_at'    => now(),
            ]);

        return redirect()
            ->route('admin.staff-payment.index')
            ->withSuccessMessage('Payment updated successfully.');
    }

    
}