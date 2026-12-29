<?php

namespace App\Http\Controllers;

use App\Services\ReportingCatalogue;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class CatalogueController extends Controller
{
    private const HEADERS = ['Cache-Control'=>'private, no-store','Vary'=>'Accept','Referrer-Policy'=>'no-referrer'];

    public function __construct(private ReportingCatalogue $catalogue) {}

    private function actor(Request $request): string
    {
        $id = $request->user()->getKey();
        $this->catalogue->admin((int)$id);
        return (string)$id;
    }

    public function index(Request $request)
    {
        $viewer = $this->actor($request);
        $kind = $request->query('kind','district');
        abort_unless(is_string($kind) && isset(ReportingCatalogue::TYPES[$kind]),422);
        $rows = $this->catalogue->rows($kind);
        $data = compact('viewer','kind','rows');
        if ($request->expectsJson()) return response()->json($data,200,self::HEADERS);
        return response()->view('catalogue.index',$data,200,self::HEADERS);
    }

    public function show(Request $request, string $kind, string $id)
    {
        $viewer = $this->actor($request);
        $page = $request->query('page','1');
        abort_unless(ctype_digit($id) && strlen($id)<=18 && is_string($page) &&
            preg_match('/^[1-9][0-9]{0,7}$/D',$page),422);
        return response()->json(compact('viewer')+$this->catalogue->detail($kind,(int)$id,(int)$page),200,self::HEADERS);
    }

    public function save(Request $request, string $kind)
    {
        $viewer = $this->actor($request);
        abort_unless($request->isJson() && $request->expectsJson(),415);
        $input = $request->json()->all();
        $action = $input['action'] ?? '';
        $rules = [
            'confirmed'=>['required','accepted'],
            'action'=>['required','string',Rule::in(['add','rename','enable','disable'])],
            'reason'=>['bail','required','string','max:500','regex:/[\p{L}\p{N}]/u','not_regex:/[\p{Cc}\p{Cs}]/u'],
        ];
        if ($action!=='add') {
            $rules['id'] = ['required','integer:strict','min:1'];
            $rules['version'] = ['required','integer:strict','between:0,4294967294'];
        }
        if ($action==='add' || $action==='rename') {
            $rules['name'] = ['bail','required','string','max:'.ReportingCatalogue::TYPES[$kind][3],
                'regex:/\p{L}/u',"regex:~^[\p{L}\p{M}\p{N}\p{Zs}\x{200C}\x{200D}&'’().,–-]+$~uD"];
        }
        abort_if($request->query() || array_diff(array_keys($input),array_keys($rules)),422,'Unexpected fields.');
        $data = validator($input,$rules,[
            'name.regex'=>'Use a name with letters and simple punctuation.',
            'reason.regex'=>'Enter a short reason on one line.',
            'confirmed.accepted'=>'Review and confirm this change.',
        ])->validate();
        $result = $this->catalogue->save((int)$viewer,$kind,$data);
        return response()->json(compact('viewer')+$result,$action==='add'?201:200,self::HEADERS);
    }
}
