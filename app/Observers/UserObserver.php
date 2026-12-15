<?php

namespace App\Observers;

use App\Jobs\NodeUserSyncJob;
use App\Models\User;

/**
 * v2_user 套餐数据保存在 plans JSON 列；套餐变更触发节点同步。
 */
class UserObserver
{
  public bool $afterCommit = true;

  public function updated(User $user): void
  {
    if ($user->wasChanged(['uuid', 'banned', 'plans'])) {
      NodeUserSyncJob::dispatch($user->id, 'updated');
    }
  }

  public function created(User $user): void
  {
    NodeUserSyncJob::dispatch($user->id, 'created');
  }

  public function deleted(User $user): void
  {
    NodeUserSyncJob::dispatch($user->id, 'deleted');
  }
}
