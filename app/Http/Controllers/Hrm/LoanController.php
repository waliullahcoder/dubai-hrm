<?php

namespace App\Http\Controllers\Hrm;
use App\Models\Client;
use App\Models\ClientCategory;
use App\Models\Category;
use App\Models\CoaSetup;
use App\Models\Staff;
use App\Models\User;
use App\Models\Role;
use App\Http\Controllers\Controller;
use App\Services\ActionButtons\ActionButtons;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use Yajra\DataTables\Facades\DataTables;

class LoanController extends Controller
{
    /**
     * Display a listing of the resource.
     */
 public function index()
    {

        if (request()->ajax()) {
            $model = DB::table('hrm_employee_loan as el')
                ->leftJoin('staff as e', 'e.id', '=', 'el.employee_id')
                ->select(
                    'el.id',
                    'e.code as employee_code',
                    'e.name',
                    'el.loan_type',
                    'el.payroll_month',
                    'el.payroll_year',
                    'el.loan_amount',
                    'el.installment_amount',
                    'el.total_installments',
                    'el.loan_date',
                    'el.status'
                )->orderBy('id','desc');

            return DataTables::of($model)
    
                ->editColumn('payroll_month', function ($row) {
                
                    return date('F', mktime(0, 0, 0, $row->payroll_month, 1));
                })

                ->editColumn('loan_date', function ($row) {
                    return date('d M, Y', strtotime($row->loan_date));
                })

                ->editColumn('loan_amount', function ($row) {
                    return number_format($row->loan_amount, 2);
                })

                ->editColumn('status', function ($row) {
                    if ($row->status == 'Pending') {
                        return '<span class="badge bg-warning">Pending</span>';
                    }

                    if ($row->status == 'Approved') {
                        return '<span class="badge bg-info">Approved</span>';
                    }

                    return '<span class="badge bg-success">Paid</span>';
                })

                ->addColumn('actions', function ($row) {
                    $btn = '';

                    if(auth()->user()->can('admin.employee-loan.show')){
                        $btn .= '<a href="'.route('admin.employee-loan.show',$row->id).'"
                            class="btn btn-sm btn-primary">
                            <i class="fas fa-eye"></i>
                        </a>';
                    }

                    if(auth()->user()->can('admin.employee-loan.edit')){
                        $btn .= '<a href="'.route('admin.employee-loan.edit',$row->id).'"
                            class="btn btn-sm btn-warning">
                            <i class="fas fa-edit"></i>
                        </a>';
                    }

                    if(auth()->user()->can('admin.employee-loan.destroy')){
                        $btn .= '<button
                            class="btn btn-sm btn-danger link-delete"
                            data-url="'.route('admin.employee-loan.destroy',$row->id).'">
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

        return view('hrm.employee_loan.index');
    }

    public function advanceLoanReport(Request $request){
         $staffs = DB::table('staff')
            ->where('status', 1)
            ->orderBy('name')
            ->get();
            $staff = Staff::where('id', $request->employee_id)->first();
          if($staff){
              $department = Category::where('id', $staff->department_id)->first();
              $loans = DB::table('hrm_employee_loan')->orderBy('id','desc')->where('employee_id', $request->employee_id)->get();
               $advance_payments = DB::table('hrm_payments')->where('status', 'Advance')->orderBy('id','desc')->where('employee_id', $request->employee_id)->get();
              return view('hrm.employee_loan.advance-loan-report-print', compact('staff','department','loans','advance_payments'));
          }
            return view('hrm.employee_loan.advance-loan-report', compact('staffs'));   
    }

  public function create()
    {
        $employees = DB::table('staff')
            ->where('status', 1)
            ->orderBy('name')
            ->get();

        return view('hrm.employee_loan.create', compact('employees'));
    }

    public function employeeInfo(Request $request)
    {
        $q = DB::table('staff')->where('status', 1);

        if ($request->filled('employee_id')) {
            $q->where('id', $request->employee_id);
        } elseif ($request->filled('phone')) {
            $q->where('phone', trim($request->phone));
        } else {
            return response()->json(['message' => 'Invalid'], 422);
        }

        $staff = $q->first();
        if (!$staff) {
            return response()->json(['message' => 'Not found'], 404);
        }

        $loans = DB::table('hrm_employee_loan')->where('employee_id', $staff->id);
        $last  = (clone $loans)->orderByDesc('id')->first();

        $loanSum   = (clone $loans)->sum('loan_amount');
        $recovered = (clone $loans)->sum('installment_amount');
        $advPaid   = DB::table('hrm_payments')
            ->where('status', 'Advance')
            ->where('employee_id', $staff->id)
            ->sum('payment_amount');
    
        return response()->json([
            'id'               => $staff->id,
            'name'             => $staff->name,
            'phone'            => $staff->phone,
            'national_id'      => $staff->national_id ?? null,
            'code'             => $staff->code,
            'prev_date'        => $last->loan_date ?? null,
            'prev_amount'      => $last->loan_amount ?? 0,
            // 'prev_outstanding' => ($loanSum + $advPaid) - $recovered,
            'prev_outstanding' => $loanSum - $recovered,
        ]);
    }


    public function store(Request $request)
    {
        //dd("ddd", $request->all());
        $request->validate([
            'employee_id'    => 'required|exists:staff,id',
            'loan_type'      => 'required',
            'payroll_month'  => 'required|integer|between:1,12',
            'payroll_year'   => 'required|digits:4',
            'loan_amount'    => 'required|numeric|min:0',
            'installment_amount'        => 'nullable|numeric',
            'total_installments'        => 'nullable|numeric',
            'loan_date'      => 'required|date',
            'status'         => 'required|in:Pending,Approved,Paid',
            'remarks'        => 'nullable|string',
        ]);

        

        if($request->employee_id){
            $prev_total_instll=DB::table('hrm_employee_loan')->where('employee_id',$request->employee_id)->sum('total_installments');
            $total_instll_amount= ($prev_total_instll+$request->installment_amount);

             $staff = Staff::find($request->employee_id);
            if ($staff) {
                //   $total_loan_amount = DB::table('hrm_employee_loan')->where('employee_id',$request->employee_id)->sum('loan_amount') + $request->loan_amount;
                // $paid = $staff->deducted + $total_loan_amount;

                $staff->update([
                    'loan'       => $staff->loan + $request->loan_amount
                ]);
            }
        }
        DB::table('hrm_employee_loan')->insert([
            'employee_id'   => $request->employee_id,
            'loan_type'    => $request->loan_type,
            'payroll_month' => $request->payroll_month,
            'payroll_year'  => $request->payroll_year,
            'loan_amount'        => $request->loan_amount,
            'installment_amount'        => 0,
            'total_installments'        => 0,
            'loan_date'  => $request->loan_date,
            'remarks'       => $request->remarks,
            'status'        => $request->status,
            'created_by'    => auth()->id(),
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        if ($request->save_and_print == 1) {
                return redirect()->route('admin.advance.loan.report', ['employee_id' => $request->employee_id]);
            }

            return redirect()
                ->route('admin.employee-loan.index')
                ->withSuccessMessage('Employee loan added successfully.');

                
    }

    public function edit($id)
    {
        $loan = DB::table('hrm_employee_loan')->find($id);

        $employees = DB::table('staff')
            ->where('status', 1)
            ->orderBy('name')
            ->get();

        return view('hrm.employee_loan.edit', compact('loan', 'employees'));
    }

    public function update(Request $request, $id)
    {
        $request->validate([
            'employee_id'   => 'required|exists:staff,id',
            'loan_type'=> 'required',
            'payroll_month' => 'required|integer|between:1,12',
            'payroll_year'  => 'required|digits:4',
            'loan_amount'        => 'required|numeric|min:0',
            'installment_amount'        => 'nullable|numeric',
            'total_installments'        => 'nullable|numeric',
            'loan_date'  => 'required|date',
            'status'        => 'required|in:Pending,Approved,Paid',
            'remarks'       => 'nullable|string|max:1000',
        ]);
       if($request->employee_id){
            $prev_total_instll=DB::table('hrm_employee_loan')->where('employee_id',$request->employee_id)->sum('total_installments');
            $total_instll_amount= ($prev_total_instll+$request->installment_amount);
        }
        DB::table('hrm_employee_loan')
            ->where('id', $id)
            ->update([
                'employee_id'   => $request->employee_id,
                'loan_type'    => $request->loan_type,
                'payroll_month' => $request->payroll_month,
                'payroll_year'  => $request->payroll_year,
                'loan_amount'   => $request->loan_amount,
                'installment_amount' => $request->installment_amount,
                'total_installments' =>  $total_instll_amount,
                'loan_date'  => $request->loan_date,
                'remarks'       => $request->remarks,
                'status'        => $request->status,
                'updated_by'    => auth()->id(),
                'updated_at'    => now(),
            ]);

        return redirect()
            ->route('admin.employee-loan.index')
            ->withSuccessMessage('Employee loan updated successfully.');
    }

    
}