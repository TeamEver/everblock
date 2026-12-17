<?php

/**
 * Stub minimal de Db : execute() et getMsgError() au-dessus de la connexion DBAL de test.
 */
class Db
{
    private static $instance;
    private $error = '';

    public static function getInstance()
    {
        return self::$instance ?? self::$instance = new self();
    }

    public function execute($sql)
    {
        $this->error = '';
        try {
            everblock_test_connection()->executeStatement((string) $sql);
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();

            return false;
        }

        return true;
    }

    public function executeS($sql)
    {
        return everblock_test_connection()->fetchAllAssociative((string) $sql);
    }

    public function getRow($sql)
    {
        return everblock_test_connection()->fetchAssociative((string) $sql);
    }

    public function getValue($sql)
    {
        return everblock_test_connection()->fetchOne((string) $sql);
    }

    /**
     * Comme Db::update() du coeur : table sans prefixe, valeurs deja echappees par l'appelant.
     */
    public function update($table, $data, $where = '')
    {
        $sets = [];
        foreach ($data as $column => $value) {
            $sets[] = '`' . $column . "` = '" . $value . "'";
        }

        return $this->execute('UPDATE `' . _DB_PREFIX_ . $table . '` SET ' . implode(', ', $sets) . ($where !== '' ? ' WHERE ' . $where : ''));
    }

    public function getMsgError()
    {
        return $this->error;
    }
}
