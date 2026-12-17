<?php

namespace Tests\Feature;

use App\Models\Aparelho;
use App\Models\Despesa;
use App\Models\PlanoConta;
use App\Servicos\FormasPagamento;
use App\Servicos\PlanoContas;
use App\Support\EmpresaAtual;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Auditoria de segurança de 08/12/2026 (telas da gestão): achados 1, 2, 4 e 5 (docs/17-auditoria-seguranca.md). */
class SegurancaGestaoTest extends TestCase
{
    use RefreshDatabase;

    private object $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->a = $this->criarEmpresa('a');
    }

    // achado 1: usuarios e configuracoes são só do nível de acesso total

    public function test_nivel_comum_nao_recebe_usuarios_nem_configuracoes(): void
    {
        $adm = $this->actingAs($this->a->admin);
        $adm->post('/niveis', ['nome' => 'Quase dono', 'permissoes' => ['desconto', 'configuracoes', 'usuarios']])
            ->assertSessionHasErrors(['permissoes.1', 'permissoes.2']);
        $adm->put("/niveis/{$this->a->niveis->gerente->id}", ['nome' => 'Gerente', 'permissoes' => ['usuarios']])
            ->assertSessionHasErrors('permissoes.0');
        // a tela de níveis nem mostra essas duas
        $adm->get('/niveis/novo')->assertInertia(fn ($p) => $p
            ->where('catalogo', fn ($grupos) => collect($grupos)->flatMap(fn ($g) => collect($g['itens'])->pluck('chave'))
                ->intersect(['configuracoes', 'usuarios'])->isEmpty())
            ->where('so_acesso_total', ['Configurações', 'Usuários e registro de atividades']));
    }

    public function test_chave_de_acesso_total_gravada_num_nivel_comum_nao_vale(): void
    {
        // como se tivesse ficado gravada de antes da regra
        $this->a->niveis->gerente->forceFill(['permissoes' => ['configuracoes', 'usuarios', 'desconto']])->save();
        $g = $this->actingAs($this->a->gerente->fresh());
        foreach (['/usuarios', '/usuarios/novo', '/niveis', '/empresa', '/configuracoes/backup', '/configuracoes/inter', '/atividades'] as $url) {
            $g->get($url)->assertForbidden();
        }
        // não cria administrador nem troca a senha do administrador
        $g->post('/usuarios', ['nome' => 'Intruso', 'login' => 'intruso', 'senha' => 'segredo99', 'senha_confirmation' => 'segredo99',
            'nivel_id' => $this->a->niveis->admin->id])->assertForbidden();
        $g->put("/usuarios/{$this->a->admin->id}", ['nome' => 'Admin', 'login' => 'a-admin', 'senha' => 'segredo99', 'senha_confirmation' => 'segredo99',
            'nivel_id' => $this->a->niveis->admin->id, 'ativo' => true])->assertForbidden();
        $this->assertSame($this->a->admin->senha, $this->a->admin->fresh()->senha);
        // não dá as chaves de volta ao próprio nível
        $g->put("/niveis/{$this->a->niveis->gerente->id}", ['nome' => 'Gerente', 'permissoes' => ['desconto']])->assertForbidden();
        // o menu também não recebe
        $g->get('/')->assertInertia(fn ($p) => $p->where('auth.permissoes', ['desconto']));
        // e a tela de edição não devolve a chave antiga (salvar de novo limpa)
        $this->actingAs($this->a->admin)->get("/niveis/{$this->a->niveis->gerente->id}")
            ->assertInertia(fn ($p) => $p->where('nivel.permissoes', ['desconto']));
    }

    public function test_administrador_continua_com_tudo(): void
    {
        $adm = $this->actingAs($this->a->admin);
        foreach (['/usuarios', '/niveis', '/empresa', '/configuracoes/backup', '/atividades'] as $url) {
            $adm->get($url)->assertOk();
        }
    }

    // achado 2: o backup do servidor inteiro é só da empresa dona do servidor

    public function test_backup_so_na_empresa_dona_do_servidor(): void
    {
        $b = $this->criarEmpresa('b');
        $adm = $this->actingAs($b->admin);
        $adm->get('/configuracoes/backup')->assertForbidden();
        $adm->post('/configuracoes/backup/google', ['client_id' => 'x.apps.googleusercontent.com', 'client_secret' => 'y',
            'senha' => 'uma senha bem longa', 'senha_confirmation' => 'uma senha bem longa', 'dias' => 30])->assertForbidden();
        $adm->post('/configuracoes/backup/agora')->assertForbidden();
        $this->assertDatabaseMissing('integracoes', ['tipo' => 'google_drive']);
        $this->actingAs($this->a->admin)->get('/configuracoes/backup')->assertOk();
    }

    // achado 4: comprovante com a extensão do conteúdo e tipo fixo ao abrir

    public function test_comprovante_guardado_pelo_conteudo_e_aberto_como_pdf(): void
    {
        Storage::fake('local');
        app(EmpresaAtual::class)->definir($this->a->empresa->id);
        PlanoContas::garantirPadrao();
        FormasPagamento::garantirPadrao();
        $conta = PlanoConta::where('nome', 'Energia')->firstOrFail();
        $adm = $this->actingAs($this->a->admin);

        // conteúdo de PDF com nome de página
        $adm->post('/pagar', ['descricao' => 'Luz', 'conta_id' => $conta->id, 'competencia' => '2026-11', 'vencimento' => '2026-11-20', 'valor' => 100,
            'comprovante' => UploadedFile::fake()->create('pagina.html', 10, 'application/pdf')])->assertRedirect('/pagar');
        $d = Despesa::firstOrFail();
        $this->assertStringEndsWith('.pdf', $d->comprovante);
        $this->assertSame('pagina.html', $d->comprovante_nome);
        $this->assertSame('application/pdf', $adm->get("/pagar/{$d->id}/comprovante")->assertOk()->headers->get('Content-Type'));

        // arquivo guardado antes da correção com outra extensão: baixa, não abre na tela
        Storage::disk('local')->put('comprovantes/antigo.html', '<h1>falso</h1>');
        $d->forceFill(['comprovante' => 'comprovantes/antigo.html'])->save();
        $r = $adm->get("/pagar/{$d->id}/comprovante")->assertOk();
        $this->assertSame('application/octet-stream', $r->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment', $r->headers->get('Content-Disposition'));

        // arquivo antigo sem extensão mas com conteúdo de PDF: abre na tela como PDF
        Storage::disk('local')->put('comprovantes/antigo', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");
        $d->forceFill(['comprovante' => 'comprovantes/antigo'])->save();
        $r = $adm->get("/pagar/{$d->id}/comprovante")->assertOk();
        $this->assertSame('application/pdf', $r->headers->get('Content-Type'));
        $this->assertStringStartsWith('inline', $r->headers->get('Content-Disposition'));
    }

    // achado 5: aparelho só com unidade da própria empresa

    public function test_aparelho_nao_aceita_unidade_de_outra_empresa(): void
    {
        $b = $this->criarEmpresa('b');
        $adm = $this->actingAs($this->a->admin);
        $adm->post('/configuracoes/aparelhos', ['nome' => 'Celular', 'unidade_id' => $b->unidade->id])->assertSessionHasErrors('unidade_id');
        $adm->post('/configuracoes/aparelhos', ['nome' => 'Celular', 'unidade_id' => $this->a->unidade->id])->assertSessionHasNoErrors();
        $aparelho = app(EmpresaAtual::class)->como($this->a->empresa->id, fn () => Aparelho::firstOrFail());
        $adm->put("/configuracoes/aparelhos/{$aparelho->id}", ['nome' => 'Celular', 'unidade_id' => $b->unidade->id])->assertSessionHasErrors('unidade_id');
        $this->assertSame($this->a->unidade->id, $aparelho->fresh()->unidade_id);
    }
}
