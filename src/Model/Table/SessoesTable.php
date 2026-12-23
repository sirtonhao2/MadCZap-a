<?php
declare(strict_types=1);

namespace App\Model\Table;

use App\Model\Entity\Sessao;
use Cake\ORM\Table;
use Cake\Utility\Text;

final class SessoesTable extends Table
{
    public function initialize(array $config): void
    {
        parent::initialize($config);
        $this->setTable('sessoes');
        $this->setPrimaryKey('uuid');
        $this->setEntityClass(Sessao::class);
    }

    public function criar(string $nome): Sessao
    {
        $sessao = new Sessao();
        $sessao->set('uuid', Text::uuid());
        $sessao->set('nome', $nome);
        $sessao->set('criada_em', gmdate(DATE_ATOM));
        $this->saveOrFail($sessao);

        return $sessao;
    }

    public function definirRetomada(string $uuid, bool $ativa): void
    {
        $this->updateAll(['restaurar' => (int) $ativa], ['uuid' => $uuid]);
    }

    public function paraRetomar(): array
    {
        return $this->find()->select(['uuid'])->where(['restaurar' => 1])->all()->extract('uuid')->toList();
    }

    public function buscar(string $uuid): ?Sessao
    {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $uuid)) {
            return null;
        }

        return $this->find()->where(['uuid' => $uuid])->first();
    }
}
