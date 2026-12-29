<?php

namespace App\Http\Controllers;

use App\Models\Incident;
use App\Services\IncidentHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class IncidentHistoryController extends Controller
{
    private const HEADERS = ['Cache-Control'=>'private, no-store','Referrer-Policy'=>'no-referrer',
        'X-Content-Type-Options'=>'nosniff','Vary'=>'Accept'];

    public function __construct(private IncidentHistory $history) {}

    private function officer(Request $request): int
    {
        Gate::authorize('reviewAny', Incident::class);
        return (int)$request->user()->getKey();
    }

    private function filters(Request $request): array
    {
        $validator = validator($request->query(),[
            'box'=>['nullable','string',Rule::in(array_keys(IncidentHistory::FILTERS))],
            'q'=>['nullable','string','max:150'],
            'page'=>['sometimes','integer','min:1','max:1000000'],
            'part'=>['sometimes','integer','min:1','max:1000000'],
        ]);
        abort_if($validator->fails(),422,'Check your search and page number.');
        $data = $validator->validated();
        return ['q'=>trim($data['q'] ?? ''), 'box'=>$data['box'] ?? 'all','page'=>(int)($data['page'] ?? 1)];
    }

    public function index(Request $request)
    {
        $actor = $this->officer($request);
        $filters = $this->filters($request);
        $data = compact('actor','filters') + $this->history->search($actor,$filters);
        if ($request->expectsJson()) {
            return response()->json(['viewer'=>(string)$actor,'html'=>view('history.list',$data)->render()],
                200,self::HEADERS);
        }
        return response()->view('history.index',$data,200,self::HEADERS);
    }

    public function show(Request $request, string $reference)
    {
        $actor = $this->officer($request);
        $filters = $this->filters($request);
        if ($request->expectsJson() && $request->hasHeader('X-History-Version')) {
            $stamp = $this->history->stamp($actor,$reference);
            if ($request->header('X-History-Version') === $stamp) {
                return response()->json(['viewer'=>(string)$actor,'reference'=>$reference,'stamp'=>$stamp],200,self::HEADERS);
            }
        }
        $data = compact('actor','filters') + $this->history->detail($actor,$reference,(int)$request->query('part',1));
        if ($request->expectsJson()) {
            return response()->json(['viewer'=>(string)$actor,'reference'=>$reference,'stamp'=>$data['stamp'],
                'html'=>view('history.record',$data)->render(),'version'=>$data['version'],'key'=>(string)Str::uuid(),
                'revision'=>(int)$data['report']->revision,'current'=>$data['current']],200,self::HEADERS);
        }
        return response()->view('history.show',$data+['key'=>(string)Str::uuid()],200,self::HEADERS);
    }

    public function store(Request $request, string $reference)
    {
        $actor = $this->officer($request);
        abort_unless($request->isJson() && $request->expectsJson(),415);
        $payload = $request->json()->all();
        $keys = ['field','value','reason','key','version','revision'];
        abort_if(array_diff(array_keys($payload),$keys) || $request->query(),422,'Unexpected fields.');
        $field = $payload['field'] ?? '';
        $max = is_string($field) ? (IncidentHistory::LIMITS[$field] ?? 150) : 150;
        $text = ['bail','required','string','regex:/[^\s\p{Z}\p{C}]/u','not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/'];
        $value = [...$text,"max:$max"];
        if ($field !== 'description') $value[] = 'not_regex:/[\r\n]/';
        $data = validator($payload,[
            'field'=>['required','string',Rule::in(array_keys(IncidentHistory::FIELDS))],
            'value'=>$value, 'reason'=>[...$text,'max:1000'],
            'key'=>['required','string','uuid:4'],
            'version'=>['required','integer:strict','between:0,4294967294'],
            'revision'=>['required','integer:strict','between:1,4294967295'],
        ],[
            'value.regex'=>'Enter the corrected text.', 'reason.regex'=>'Enter the reason for this change.',
            'value.not_regex'=>'Use plain text. Only a description can span multiple lines.',
        ])->validate();
        $result = $this->history->append($actor,$reference,$data);
        return response()->json($result,$result['created'] ? 201 : 200,self::HEADERS);
    }
}
