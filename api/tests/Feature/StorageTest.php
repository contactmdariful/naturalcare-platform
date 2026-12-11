<?php

namespace Tests\Feature;

use App\Edge\Registry;
use App\Supa\Jwt;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class StorageTest extends TestCase
{
    private string $bk = 'product-images';

    protected function tearDown(): void
    {
        $d = storage_path('app/objects/'.$this->bk.'/t-test');
        if (is_dir($d)) {
            foreach (glob($d.'/*') as $f) {
                @unlink($f);
            }
            @rmdir($d);
        }
        parent::tearDown();
    }

    private function h(?string $tok = null): array
    {
        return ['Authorization' => 'Bearer '.($tok ?? Registry::serviceToken()), 'apikey' => 'x'];
    }

    public function test_upload_list_sign_read_move_remove(): void
    {
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $up = fn (string $name, array $extra = []) => $this->withHeaders($this->h() + $extra)->post("/storage/v1/object/{$this->bk}/t-test/$name", ['cacheControl' => '3600', '' => UploadedFile::fake()->createWithContent($name, $png)], ['Accept' => 'application/json']);

        $up('a.png')->assertOk()->assertJson(['Key' => "{$this->bk}/t-test/a.png"]);
        // duplicate refused unless x-upsert
        $up('a.png')->assertStatus(400)->assertJson(['statusCode' => '409']);
        $up('a.png', ['x-upsert' => 'true'])->assertOk();

        // anonymous cannot write
        $this->flushHeaders()->withHeaders(['apikey' => 'x'])->post("/storage/v1/object/{$this->bk}/t-test/evil.png", ['' => UploadedFile::fake()->createWithContent('e.png', $png)])
            ->assertStatus(403)->assertSee('row-level security');
        // path traversal refused
        $this->call('POST', "/storage/v1/object/{$this->bk}/t-test/..%2Fx.png", [], [], [], $this->transformHeadersToServerVars($this->h() + ['Accept' => 'application/json']), 'abc')->assertStatus(400);

        // list
        $l = $this->flushHeaders()->withHeaders($this->h())->postJson("/storage/v1/object/list/{$this->bk}", ['prefix' => 't-test', 'limit' => 10, 'sortBy' => ['column' => 'created_at', 'order' => 'desc']])->assertOk()->json();
        $this->assertSame('a.png', $l[0]['name']);
        $this->assertSame(strlen($png), $l[0]['metadata']['size']);
        $this->assertSame('image/png', $l[0]['metadata']['mimetype']);
        $this->flushHeaders()->withHeaders(['apikey' => 'x'])->postJson("/storage/v1/object/list/{$this->bk}", ['prefix' => 't-test'])->assertOk()->assertExactJson([]);

        // sign -> anonymous GET via token
        $s = $this->flushHeaders()->withHeaders($this->h())->postJson("/storage/v1/object/sign/{$this->bk}/t-test/a.png", ['expiresIn' => 600])->assertOk()->json('signedURL');
        $this->assertStringStartsWith("/object/sign/{$this->bk}/t-test/a.png?token=", $s);
        $r = $this->flushHeaders()->get('/storage/v1'.$s)->assertOk();
        $this->assertSame('image/png', $r->headers->get('Content-Type'));
        $this->assertSame($png, file_get_contents($r->baseResponse->getFile()->getPathname()));
        $this->flushHeaders()->get("/storage/v1/object/sign/{$this->bk}/t-test/a.png?token=".Jwt::encode(['iss' => 'storage', 'url' => "{$this->bk}/t-test/other.png", 'exp' => time() + 60]))->assertStatus(400);
        $this->flushHeaders()->get("/storage/v1/object/sign/{$this->bk}/t-test/a.png?token=".Jwt::encode(['iss' => 'storage', 'url' => "{$this->bk}/t-test/a.png", 'exp' => time() - 5]))->assertStatus(400);
        $this->flushHeaders()->withHeaders($this->h())->postJson("/storage/v1/object/sign/{$this->bk}/t-test/missing.png", ['expiresIn' => 60])->assertStatus(400);
        $many = $this->flushHeaders()->withHeaders($this->h())->postJson("/storage/v1/object/sign/{$this->bk}", ['expiresIn' => 60, 'paths' => ['t-test/a.png', 't-test/nope.png']])->assertOk()->json();
        $this->assertNull($many[0]['error']);
        $this->assertNotNull($many[1]['error']);

        // public read, authenticated read
        $this->flushHeaders()->get("/storage/v1/object/public/{$this->bk}/t-test/a.png")->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->flushHeaders()->get("/storage/v1/object/public/{$this->bk}/t-test/missing.png")->assertStatus(400);
        $this->flushHeaders()->get("/storage/v1/object/public/nope/t-test/a.png")->assertStatus(400);
        $this->flushHeaders()->withHeaders($this->h())->get("/storage/v1/object/authenticated/{$this->bk}/t-test/a.png")->assertOk();
        $this->flushHeaders()->withHeaders(['apikey' => 'x'])->get("/storage/v1/object/authenticated/{$this->bk}/t-test/a.png")->assertStatus(400);

        // move + copy + remove
        $this->flushHeaders()->withHeaders($this->h())->postJson('/storage/v1/object/move', ['bucketId' => $this->bk, 'sourceKey' => 't-test/a.png', 'destinationKey' => 't-test/b.png'])->assertOk();
        $this->flushHeaders()->withHeaders($this->h())->postJson('/storage/v1/object/copy', ['bucketId' => $this->bk, 'sourceKey' => 't-test/b.png', 'destinationKey' => 't-test/c.png'])->assertOk();
        $rm = $this->flushHeaders()->withHeaders($this->h())->deleteJson("/storage/v1/object/{$this->bk}", ['prefixes' => ['t-test/b.png', 't-test/c.png', 't-test/ghost.png']])->assertOk()->json();
        $this->assertCount(2, $rm);
        $this->flushHeaders()->get("/storage/v1/object/public/{$this->bk}/t-test/b.png")->assertStatus(400);
    }

    public function test_raw_body_upload_and_size_limit(): void
    {
        $h = $this->transformHeadersToServerVars($this->h() + ['Content-Type' => 'image/png', 'Accept' => 'application/json']);
        $this->call('POST', "/storage/v1/object/{$this->bk}/t-test/raw.bin", [], [], [], $h, 'abc')->assertOk();
        $this->assertSame('abc', file_get_contents(storage_path("app/objects/{$this->bk}/t-test/raw.bin")));
        // customer-reviews is capped at 5 MB
        $big = $this->call('POST', '/storage/v1/object/customer-reviews/t-test/big.bin', [], [], [], $h, str_repeat('x', 5242881));
        $big->assertStatus(413)->assertJson(['statusCode' => '413']);
        $this->call('POST', '/storage/v1/object/unknown-bucket/x.png', [], [], [], $h, 'abc')->assertStatus(404);
    }
}
