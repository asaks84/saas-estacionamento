<?php

namespace App\Servicos\Nfse;

use App\Models\Nfse;
use App\Support\Documento;
use DOMDocument;
use DOMXPath;

/**
 * DANFSe v2.0 (NT SE/CGNFS-e 008/2026 v1.02): os campos da nota tirados do XML autorizado que o sistema guardou.
 * A API de DANFSe do ADN foi suspensa em 03/08/2026; a página de impressão (NotasFiscais/Danfse) monta o documento.
 * Só lê o XML: nada que não esteja nele é impresso (regra da NT), exceto nomes de códigos (município, opções).
 * Valores e datas vão crus; a tela formata. Campo vazio vira "-" na tela (nota 12 da NT).
 */
class Danfse
{
    private const UF = ['11' => 'RO', '12' => 'AC', '13' => 'AM', '14' => 'RR', '15' => 'PA', '16' => 'AP', '17' => 'TO', '21' => 'MA', '22' => 'PI',
        '23' => 'CE', '24' => 'RN', '25' => 'PB', '26' => 'PE', '27' => 'AL', '28' => 'SE', '29' => 'BA', '31' => 'MG', '32' => 'ES', '33' => 'RJ',
        '35' => 'SP', '41' => 'PR', '42' => 'SC', '43' => 'RS', '50' => 'MS', '51' => 'MT', '52' => 'GO', '53' => 'DF'];

    // shortcut: só os municípios do Dps::MUNICIPIOS têm nome; fora deles sai o código IBGE. Tabela do IBGE se houver cliente de outra cidade
    private const MUNICIPIOS = ['3548500' => 'Santos', '3551009' => 'São Vicente', '3518701' => 'Guarujá', '3541000' => 'Praia Grande',
        '3513504' => 'Cubatão', '3506359' => 'Bertioga', '3531100' => 'Mongaguá', '3522109' => 'Itanhaém', '3537602' => 'Peruíbe', '3550308' => 'São Paulo'];

    private const TP_EMIT = ['1' => 'Prestador', '2' => 'Tomador', '3' => 'Intermediário'];

    private const C_STAT = ['100' => 'NFS-e Gerada', '101' => 'NFS-e de Substituição Gerada', '102' => 'NFS-e de Decisão Judicial ou Administrativa', '103' => 'NFS-e Avulsa'];

    private const FIN_NFSE = ['0' => 'NFS-e regular'];

    private const AMB_GER = ['1' => 'Prefeitura', '2' => 'Sistema Nacional da NFS-e'];

    private const TP_AMB = ['1' => 'Produção', '2' => 'Produção restrita'];

    private const TRIB_ISSQN = ['1' => 'Operação Tributável', '2' => 'Imunidade', '3' => 'Exportação de Serviço', '4' => 'Não Incidência'];

    private const RET_ISSQN = ['1' => 'Não Retido', '2' => 'Retido pelo Tomador', '3' => 'Retido pelo Intermediário'];

    private DOMXPath $x;

    public static function dados(Nfse $nota): array
    {
        abort_unless($nota->xml_nfse, 404);

        return (new self($nota->xml_nfse))->montar($nota);
    }

    public function __construct(string $xml)
    {
        $d = new DOMDocument;
        $d->loadXML($xml, LIBXML_NONET);
        $this->x = new DOMXPath($d);
        $this->x->registerNamespace('n', Dps::NS);
    }

    /** texto da tag pelo caminho a partir do infNFSe ("DPS/infDPS/toma/xNome"); vazio se não houver */
    private function v(string $caminho): string
    {
        $q = '//n:infNFSe/'.implode('/', array_map(fn ($p) => 'n:'.$p, explode('/', $caminho)));

        return trim((string) ($this->x->query($q)->item(0)?->textContent ?? ''));
    }

    private function tem(string $caminho): bool
    {
        return $this->x->query('//n:infNFSe/'.implode('/', array_map(fn ($p) => 'n:'.$p, explode('/', $caminho))))->length > 0;
    }

    private function num(string $caminho): ?float
    {
        $v = $this->v($caminho);

        return $v === '' ? null : (float) $v;
    }

    private static function municipio(string $codigo, string $nome = ''): string
    {
        if ($codigo === '') {
            return $nome;
        }

        return ($nome ?: (self::MUNICIPIOS[$codigo] ?? $codigo)).' / '.(self::UF[substr($codigo, 0, 2)] ?? '');
    }

    private static function cep(string $cep): string
    {
        return strlen($cep) === 8 ? substr($cep, 0, 2).'.'.substr($cep, 2, 3).'-'.substr($cep, 5) : $cep;
    }

    /** prestador, tomador, destinatário ou intermediário; null quando o bloco não está na nota */
    private function pessoa(string $base, string $nomeMunicipio = ''): ?array
    {
        if (! $this->tem($base)) {
            return null;
        }
        $doc = $this->v("$base/CNPJ") ?: $this->v("$base/CPF") ?: $this->v("$base/NIF");
        $end = $this->tem("$base/end") ? "$base/end" : null;
        $cMun = $end ? $this->v("$end/endNac/cMun") : '';

        return [
            'documento' => $doc ? Documento::formatar($doc) : '',
            'im' => $this->v("$base/IM"),
            'fone' => $this->v("$base/fone"),
            'nome' => $this->v("$base/xNome"),
            'municipio' => $end ? ($cMun ? self::municipio($cMun, $nomeMunicipio) : $this->v("$end/endExt/xCidade")) : '',
            'ibge_cep' => $end ? ($cMun ? $cMun.' / '.self::cep($this->v("$end/endNac/CEP")) : $this->v("$end/endExt/cEndPost")) : '',
            'endereco' => $end ? implode(', ', array_filter([$this->v("$end/xLgr"), $this->v("$end/nro"), $this->v("$end/xCpl"), $this->v("$end/xBairro")])) : '',
            'email' => $this->v("$base/email"),
        ];
    }

    private function montar(Nfse $nota): array
    {
        $tpAmb = $this->v('DPS/infDPS/tpAmb');
        $cTribNac = $this->v('DPS/infDPS/serv/cServ/cTribNac');
        $cNbs = $this->v('DPS/infDPS/serv/cServ/cNBS');
        $cLocPrest = $this->v('DPS/infDPS/serv/locPrest/cLocPrestacao');
        $cLocIncid = $this->v('cLocIncid');

        // prestador: a DPS do sistema só manda CNPJ e regime (nome e endereço vêm do cadastro nacional, no emit da nota)
        $prest = $this->pessoa('DPS/infDPS/prest');
        $emit = $this->pessoa('emit');
        if ($emit && $this->tem('emit/enderNac')) {
            $e = 'emit/enderNac';
            $emit['municipio'] = self::municipio($this->v("$e/cMun"), $this->v('xLocEmi'));
            $emit['ibge_cep'] = $this->v("$e/cMun").' / '.self::cep($this->v("$e/CEP"));
            $emit['endereco'] = implode(', ', array_filter([$this->v("$e/xLgr"), $this->v("$e/nro"), $this->v("$e/xCpl"), $this->v("$e/xBairro")]));
        }
        $prestador = array_merge($emit ?? [], array_filter($prest ?? []));

        // PIS/COFINS: retidos entram em "Contribuições Sociais - Retidas" e a linha de débito próprio fica zero (NT 008, 2.4.5)
        $tpRet = $this->v('DPS/infDPS/valores/trib/tribFed/piscofins/tpRetPisCofins');
        [$retTexto, $retPis, $retCofins] = ConfigNfse::RET_PIS_COFINS[$tpRet] ?? ['', false, false];
        $pis = $this->num('DPS/infDPS/valores/trib/tribFed/piscofins/vPis');
        $cofins = $this->num('DPS/infDPS/valores/trib/tribFed/piscofins/vCofins');
        $csll = $this->num('DPS/infDPS/valores/trib/tribFed/vRetCSLL');
        $contribRetidas = ($csll === null && ! $retPis && ! $retCofins) ? null
            : round((float) $csll + ($retPis ? (float) $pis : 0) + ($retCofins ? (float) $cofins : 0), 2);

        $tribMun = $this->tem('DPS/infDPS/valores/trib/tribMun');
        $tm = 'DPS/infDPS/valores/trib/tribMun';
        $ibs = 'IBSCBS';

        $vLiq = $this->num('valores/vLiq');
        $totIbsCbs = $this->tem("$ibs/totCIBS") ? round((float) $this->num("$ibs/totCIBS/gIBS/vIBSTot") + (float) $this->num("$ibs/totCIBS/gCBS/vCBS"), 2) : null;

        return [
            'cancelada' => $nota->situacao === 'cancelada',
            'sem_validade' => $tpAmb === '2',
            'cabecalho' => [
                'municipio' => $this->v('xLocEmi') ? $this->v('xLocEmi').' / '.$this->v('emit/enderNac/UF') : '',
                'ambiente_gerador' => self::AMB_GER[$this->v('ambGer')] ?? $this->v('ambGer'),
                'tipo_ambiente' => self::TP_AMB[$tpAmb] ?? $tpAmb,
            ],
            'nfse' => [
                'chave' => preg_replace('/^NFS/', '', (string) $this->x->query('//n:infNFSe/@Id')->item(0)?->nodeValue) ?: (string) $nota->chave_acesso,
                'numero' => $this->v('nNFSe'),
                'competencia' => $this->v('DPS/infDPS/dCompet'),
                'emissao_nfse' => $this->v('dhProc'),
                'numero_dps' => $this->v('DPS/infDPS/nDPS'),
                'serie_dps' => $this->v('DPS/infDPS/serie'),
                'emissao_dps' => $this->v('DPS/infDPS/dhEmi'),
                'emitente' => self::TP_EMIT[$this->v('DPS/infDPS/tpEmit')] ?? '',
                'situacao' => self::C_STAT[$this->v('cStat')] ?? $this->v('cStat'),
                // NT 009 põe o finNFSe no infDPS; a NT 008 aponta o IBSCBS
                'finalidade' => self::FIN_NFSE[$this->tem('DPS/infDPS/finNFSe') ? $this->v('DPS/infDPS/finNFSe') : $this->v('DPS/infDPS/IBSCBS/finNFSe')] ?? '', // '0' é falso no ?:
            ],
            'prestador' => $prestador + [
                'simples' => ConfigNfse::OP_SIMPLES[$this->v('DPS/infDPS/prest/regTrib/opSimpNac')] ?? '',
                'regime_sn' => ConfigNfse::REG_AP[$this->v('DPS/infDPS/prest/regTrib/regApTribSN')] ?? '',
            ],
            'tomador' => $this->pessoa('DPS/infDPS/toma'),
            'destinatario' => $this->pessoa('DPS/infDPS/IBSCBS/dest'),
            'intermediario' => $this->pessoa('DPS/infDPS/interm'),
            'servico' => [
                'codigo' => implode(' / ', array_filter([strlen($cTribNac) === 6 ? implode('.', str_split($cTribNac, 2)) : $cTribNac, $this->v('DPS/infDPS/serv/cServ/cTribMun')])),
                'nbs' => strlen($cNbs) === 9 ? $cNbs[0].'.'.substr($cNbs, 1, 4).'.'.substr($cNbs, 5, 2).'.'.substr($cNbs, 7) : $cNbs,
                'local' => $cLocPrest ? self::municipio($cLocPrest, $this->v('xLocPrestacao')).' / BR' : $this->v('DPS/infDPS/serv/locPrest/cPaisPrestacao'),
                'descricao_codigo' => $this->v('xTribMun') ?: $this->v('xTribNac'),
                'descricao' => $this->v('DPS/infDPS/serv/cServ/xDescServ'),
            ],
            'municipal' => ! $tribMun ? null : [
                'tributacao' => self::TRIB_ISSQN[$this->v("$tm/tribISSQN")] ?? '',
                'incidencia' => $cLocIncid ? self::municipio($cLocIncid, $this->v('xLocIncid')).' / '.($this->v("$tm/cPaisResult") ?: 'BR') : '',
                'regime_especial' => (ConfigNfse::REG_ESP + ['9' => 'Outros'])[$this->v('DPS/infDPS/prest/regTrib/regEspTrib')] ?? '',
                'imunidade' => $this->v("$tm/tpImunidade"),
                'suspensao' => ['1' => 'Exigibilidade Suspensa por Decisão Judicial', '2' => 'Exigibilidade Suspensa por Processo Administrativo'][$this->v("$tm/exigSusp/tpSusp")] ?? '',
                'processo' => $this->v("$tm/exigSusp/nProcesso"),
                'beneficio' => $this->v('valores/tpBM'),
                'calculo_bm' => $this->num('valores/vCalcBM') ?? $this->num("$tm/BM/vRedBCBM"),
                'deducoes' => $this->num('DPS/infDPS/valores/vDedRed/vDR') ?? $this->num('valores/vCalcDR'),
                'desconto_incondicionado' => $this->num('DPS/infDPS/valores/vDescCondIncond/vDescIncond'),
                'base' => $this->num('valores/vBC'),
                'aliquota' => $this->num('valores/pAliqAplic'),
                'retencao' => self::RET_ISSQN[$this->v("$tm/tpRetISSQN")] ?? '',
                'issqn' => $this->num('valores/vISSQN'),
            ],
            'federal' => [
                'irrf' => $this->num('DPS/infDPS/valores/trib/tribFed/vRetIRRF'),
                'cp' => $this->num('DPS/infDPS/valores/trib/tribFed/vRetCP'),
                'contrib_retidas' => $contribRetidas,
                'pis' => $retPis ? 0.0 : $pis,
                'cofins' => $retCofins ? 0.0 : $cofins,
                'descricao_retidas' => preg_replace('/^\d+ - /', '', $retTexto),
            ],
            'ibscbs' => [
                'cst' => implode(' / ', array_filter([$this->v("DPS/infDPS/$ibs/valores/trib/gIBSCBS/CST"), $this->v("DPS/infDPS/$ibs/valores/trib/gIBSCBS/cClassTrib")])),
                'operacao' => implode(' / ', array_filter([$this->v("DPS/infDPS/$ibs/cIndOp"), $this->v("$ibs/cLocalidadeIncid"), $this->v("$ibs/xLocalidadeIncid")])),
                // exclusões e reduções da base: só existem com o grupo IBS/CBS na nota
                'exclusoes' => $this->tem($ibs) ? round((float) $this->num('DPS/infDPS/valores/vDescCondIncond/vDescIncond') + (float) $this->num("$ibs/valores/vCalcReeRepRes")
                    + (float) $this->num('valores/vISSQN') + (float) $this->num('DPS/infDPS/valores/trib/tribFed/piscofins/vPis') + (float) $this->num('DPS/infDPS/valores/trib/tribFed/piscofins/vCofins'), 2) : null,
                'base' => $this->num("$ibs/valores/vBC"),
                'red_aliq' => [$this->num("$ibs/valores/uf/pRedAliqUF"), $this->num("$ibs/valores/mun/pRedAliqMun"), $this->num("$ibs/valores/fed/pRedAliqCBS")],
                'aliq_ibs' => [$this->num("$ibs/valores/uf/pIBSUF"), $this->num("$ibs/valores/mun/pIBSMun")],
                'efet_mun' => $this->num("$ibs/valores/mun/pAliqEfetMun"),
                'efet_uf' => $this->num("$ibs/valores/uf/pAliqEfetUF"),
                'aliq_cbs' => $this->num("$ibs/valores/fed/pCBS"),
                'efet_cbs' => $this->num("$ibs/valores/fed/pAliqEfetCBS"),
                'ibs_uf' => $this->num("$ibs/totCIBS/gIBS/gIBSUFTot/vIBSUF"),
                'ibs_mun' => $this->num("$ibs/totCIBS/gIBS/gIBSMunTot/vIBSMun"),
                'ibs_total' => $this->num("$ibs/totCIBS/gIBS/vIBSTot"),
                'cbs_total' => $this->num("$ibs/totCIBS/gCBS/vCBS"),
            ],
            'total' => [
                'servico' => $this->num('DPS/infDPS/valores/vServPrest/vServ'),
                'desconto_incondicionado' => $this->num('DPS/infDPS/valores/vDescCondIncond/vDescIncond'),
                'desconto_condicionado' => $this->num('DPS/infDPS/valores/vDescCondIncond/vDescCond'),
                'retencoes' => $this->num('valores/vTotalRet'),
                'liquido' => $vLiq,
                'ibscbs' => $totIbsCbs,
                // sem IBS/CBS na nota, o líquido + IBS/CBS é o próprio líquido
                'liquido_ibscbs' => $this->num("$ibs/totCIBS/vTotNF") ?? $vLiq,
            ],
            'complementares' => implode(' | ', array_filter([
                ($t = $this->v('DPS/infDPS/serv/infoCompl/xInfComp')) ? "Inf. Cont.: $t" : '',
                ($t = $this->v('DPS/infDPS/subst/chSubstda')) ? "NFS-e Subst.: $t" : '',
                ($t = $this->v('DPS/infDPS/serv/infoCompl/docRef')) ? "Doc. Ref.: $t" : '',
                ($t = $this->v('DPS/infDPS/serv/obra/cObra')) ? "Cod. Obra: $t" : '',
                ($t = $this->v('DPS/infDPS/IBSCBS/imovel/inscImobFisc')) ? "Insc. Imob.: $t" : '',
                ($t = $this->v('DPS/infDPS/serv/atvEvento/idAtvEvt')) ? "Cod. Evt.: $t" : '',
                ($t = $this->v('DPS/infDPS/serv/infoCompl/idDocTec')) ? "Doc. Tec.: $t" : '',
                ($t = $this->v('DPS/infDPS/serv/infoCompl/gItemPed/xPed') ?: $this->v('DPS/infDPS/serv/infoCompl/xPed')) ? "Núm. Ped.: $t" : '',
                ($t = $this->v('DPS/infDPS/serv/infoCompl/gItemPed/xItemPed')) ? "Item Ped.: $t" : '',
                ($t = $this->v('xOutInf')) ? "Inf. A. T. Mun.: $t" : '',
            ])),
            'tributos' => [
                'valores' => $this->tem('DPS/infDPS/valores/trib/totTrib/vTotTrib') ? [
                    $this->num('DPS/infDPS/valores/trib/totTrib/vTotTrib/vTotTribFed'),
                    $this->num('DPS/infDPS/valores/trib/totTrib/vTotTrib/vTotTribEst'),
                    $this->num('DPS/infDPS/valores/trib/totTrib/vTotTrib/vTotTribMun')] : null,
                'percentuais' => $this->tem('DPS/infDPS/valores/trib/totTrib/pTotTrib') ? [
                    $this->num('DPS/infDPS/valores/trib/totTrib/pTotTrib/pTotTribFed'),
                    $this->num('DPS/infDPS/valores/trib/totTrib/pTotTrib/pTotTribEst'),
                    $this->num('DPS/infDPS/valores/trib/totTrib/pTotTrib/pTotTribMun')] : null,
                'simples' => $this->num('DPS/infDPS/valores/trib/totTrib/pTotTribSN'),
            ],
        ];
    }
}
