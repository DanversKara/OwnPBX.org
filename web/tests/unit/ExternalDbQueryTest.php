<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/services/IvrDataStepService.php';

// Fork adaptation of upstream 0b935bd's ExternalDbQueryTest: upstream's test
// also asserts the saved query is shared with the voice tools
// (AiAppDbLookup + BuiltinAiAgentService::parseTools), but both classes live
// in the declined modular-AI stack (c41a0d7 / dc23a2e) and do not exist in
// the fork. This test keeps the fork-present half — a saved query driving an
// IVR step — and checks the query's IVR visibility (ivrSource) for the
// verified and deactivated states instead of the AI-side metadata.
final class ExternalDbQueryTest extends TestCase
{
    public function testSavedQueryCanDriveAnIvrStep(): void
    {
        $db = getDB();
        $db->beginTransaction();
        try {
            $connection = ExternalDbService::saveConnection([
                'name' => 'Saved lookup test', 'host' => 'localhost', 'database_name' => 'test_lookup', 'username' => 'readonly',
            ])['id'];
            $data = ['query_key' => 'saved_lookup_test', 'external_db_id' => $connection, 'is_active' => 1,
                'access_mode' => 'public', 'description' => 'Account status',
                'query_sql' => 'SELECT status FROM accounts WHERE account_no = :input AND location = :did LIMIT 1'];
            $id = ExternalDbQueryService::save($data);
            $step = IvrDataStepService::saveStep(['name' => 'Saved query step', 'data_source' => 'saved_query', 'saved_query_id' => $id]);
            $this->assertTrue($step['ok']);
            $this->assertSame($data['query_sql'], IvrDataStepService::sourceOf(IvrDataStepRepository::findById($step['id']))['sql']);

            ExternalDbQueryService::save(['id' => $id, 'access_mode' => 'verified',
                'query_sql' => 'SELECT status FROM accounts WHERE account_no = :input AND customer = :var_verified_customer_id LIMIT 1'] + $data);
            $this->assertSame(0, ExternalDbQueryService::ivrSource($id)['db_id']);
            ExternalDbQueryService::save(['id' => $id, 'is_active' => 0] + $data);
            $this->assertSame(0, ExternalDbQueryService::ivrSource($id)['db_id']);
            $this->assertSame('', ExternalDbQueryService::ivrSource($id)['sql']);
        } finally {
            $db->rollBack();
        }
    }
}
