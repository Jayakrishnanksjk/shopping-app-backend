<?php

namespace App\Repositories\Eloquents;

use Exception;
use App\Models\User;
use App\Models\Store;
use App\Models\Badge;
use App\Models\Refund;
use App\Models\Product;
use App\Enums\RoleEnum;
use App\Helpers\Helpers;
use App\Enums\BadgeEnum;
use App\Enums\RequestEnum;
use App\Models\WithdrawRequest;
use App\Models\QuestionAndAnswer;
use App\GraphQL\Exceptions\ExceptionHandler;
use Prettus\Repository\Eloquent\BaseRepository;

class BadgeRepository extends BaseRepository
{
    protected $user;
    protected $stores;
    protected $refunds;
    protected $products;
    protected $questionAnswers;
    protected $withdrawRequests;

    function model()
    {
        $this->user = new User();
        $this->stores = new Store();
        $this->refunds = new Refund();
        $this->products = new Product();
        $this->withdrawRequests = new WithdrawRequest();
        $this->questionAnswers = new QuestionAndAnswer();
        return Badge::class;
    }

    /** How many rows have each value of $column, without loading the rows themselves */
    private function countByColumn($model, $column)
    {
        return $model->newQuery()->toBase()->select($column)->selectRaw('count(*) as total')
            ->groupBy($column)->pluck('total', $column);
    }

    public function countProduct($user, $roleName)
    {
        if ($this->isAuthorized($user, 'product.edit')) {
            $counts = $this->countByColumn($this->products, 'is_approved');
            $approved = $counts->filter(fn ($total, $isApproved) => (int) $isApproved !== 0)->sum();
            return [
                "total_products" => $counts->sum(),
                "total_approved_products" => $approved,
                "total_in_approved_products" => $counts->sum() - $approved,
            ];
        }
    }

    public function countStore($user, $roleName)
    {
        if ($this->isAuthorized($user, 'store.edit')) {
            $counts = $this->countByColumn($this->stores, 'is_approved');
            $approved = $counts->filter(fn ($total, $isApproved) => (int) $isApproved !== 0)->sum();
            return [
                "total_stores" => $counts->sum(),
                "total_approved_stores" => $approved,
                "total_in_approved_stores" => $counts->sum() - $approved,
            ];
        }
    }

    public function countRefund($user, $roleName)
    {
        if ($this->isAuthorized($user, 'refund.action')) {
            $counts = $this->countByColumn($this->refunds, 'status');
            return [
                "total_refunds" => $counts->sum(),
                "total_pending_refunds" => $counts->get(RequestEnum::PENDING, 0),
                "total_approved_refunds" => $counts->get(RequestEnum::APPROVED, 0),
                "total_rejected_refunds" => $counts->get(RequestEnum::REJECTED, 0),
            ];
        }
    }

    public function countWithdrawRequest($user, $roleName)
    {
        if ($this->isAuthorized($user, 'withdraw_request.action')) {
            $counts = $this->countByColumn($this->withdrawRequests, 'status');
            return [
                "total_withdraw_requests" => $counts->sum(),
                "total_pending_withdraw_requests" => $counts->get(RequestEnum::PENDING, 0),
                "total_approved_withdraw_requests" => $counts->get(RequestEnum::APPROVED, 0),
                "total_rejected_withdraw_requests" => $counts->get(RequestEnum::REJECTED, 0),
            ];
        }
    }

    public function countQuestionAnswer($user)
    {
        if ($this->isAuthorized($user, 'questions_and_answers.edit')) {
            return [
                "total_question_and_answers" => $this->questionAnswers->count(),
                "total_pending_question_and_answers" => $this->questionAnswers->whereNull('deleted_at')->whereNull('answer')->count(),
            ];
        }
    }

    public function isAuthorized($user, $permission)
    {
        $roleName = Helpers::getCurrentRoleName();
        if ($user->can($permission) && ($roleName != RoleEnum::VENDOR)) {
            return true;
        }

        return false;
    }

    public function countDefault($user, $roleName)
    {
        return [
            'product' => $this->countProduct($user, $roleName),
            'store' => $this->countStore($user, $roleName),
            'refund' => $this->countRefund($user, $roleName),
            'question_and_answer' => $this->countQuestionAnswer($user),
            'withdraw_request' => $this->countWithdrawRequest($user, $roleName)
        ];
    }

    public function index($request)
    {
        try {

            $roleName = Helpers::getCurrentRoleName();
            $userId = Helpers::getCurrentUserId();
            $user = $this->user->findOrFail($userId);

            switch($request->type) {
                case BadgeEnum::PRODUCT:
                    $badge[BadgeEnum::PRODUCT] = $this->countProduct($user, $roleName);
                    break;

                case BadgeEnum::STORE:
                    $badge[BadgeEnum::STORE] = $this->countStore($user, $roleName);
                    break;

                case BadgeEnum::REFUND:
                    $badge[BadgeEnum::REFUND] = $this->countRefund($user,$roleName);
                    break;

                case BadgeEnum::WITHDRAW_REQUEST:
                    $badge[BadgeEnum::WITHDRAW_REQUEST] = $this->countWithdrawRequest($user, $roleName);
                    break;

                case BadgeEnum::QUESTION_AND_ANSWER:
                    $badge[BadgeEnum::QUESTION_AND_ANSWER] = $this->countWithdrawRequest($user, $roleName);
                    break;

                default:
                    $badge = $this->countDefault($user, $roleName);
            }

            return $badge;

        } catch (Exception $e){

            throw new ExceptionHandler($e->getMessage(), $e->getCode());
        }
    }
}
