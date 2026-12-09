<?php declare(strict_types=1);
/**
 * @copyright   Copyright (c) Vendic B.V https://vendic.nl/
 */

namespace Vendic\HyvaCheckoutCreateAccount\Observer;

use Exception;
use Magento\Customer\Model\AccountManagement;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Exception\AlreadyExistsException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Customer\Api\AccountManagementInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\Data\CustomerInterfaceFactory;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;
use Magento\Checkout\Model\Session as CheckoutSession;
use Psr\Log\LoggerInterface;
use Vendic\HyvaCheckoutCreateAccount\Magewire\Checkbox;
use Vendic\HyvaCheckoutCreateAccount\Model\Config;
use Vendic\HyvaCheckoutCreateAccount\Model\EmailSender;

class ConvertGuestToCustomer implements ObserverInterface
{
    public function __construct(
        private CustomerInterfaceFactory $customerFactory,
        private CustomerRepositoryInterface $customerRepository,
        private AccountManagementInterface $accountManagement,
        private CheckoutSession $checkoutSession,
        private LoggerInterface $logger,
        private Config $newAccountConfig,
        private EmailSender $emailSender,
    ) {
    }

    public function execute(Observer $observer): void
    {
        /** @var Quote $quote */
        $quote = $observer->getEvent()->getQuote();

        // Return early if customer already exists or there's no email.
        if ($quote->getCustomerId() || !$quote->getCustomerEmail()) {
            return;
        }

        if (!$this->isCreateAccountChecked()) {
            return;
        }

        $customer = $this->createNewCustomerFromQuote($quote);

        if (!$customer) {
            return;
        }

        // The order was already converted from the guest quote, so assign both to the new customer.
        $quote->setCustomer($customer)
            ->setCustomerIsGuest(false)
            ->setCustomerGroupId((int)$customer->getGroupId());

        /** @var Order $order */
        $order = $observer->getEvent()->getOrder();
        $this->assignOrderToCustomer($order, $customer);

        if ($this->newAccountConfig->sendPasswordMailEnabled()) {
            $this->emailSender->sendPasswordResetEmail($customer);
        }
    }

    /**
     * Set the customer fields that Magento\Sales\Model\Order\CustomerAssignment sets.
     *
     * The order placement that follows this event saves the order, so it is not saved here.
     *
     * @param Order $order
     * @param CustomerInterface $customer
     * @return void
     */
    private function assignOrderToCustomer(Order $order, CustomerInterface $customer): void
    {
        $order->setCustomerId((int)$customer->getId())
            ->setCustomerIsGuest(0)
            ->setCustomerEmail($customer->getEmail())
            ->setCustomerFirstname($customer->getFirstname())
            ->setCustomerLastname($customer->getLastname())
            ->setCustomerMiddlename($customer->getMiddlename())
            ->setCustomerPrefix($customer->getPrefix())
            ->setCustomerSuffix($customer->getSuffix())
            ->setCustomerGroupId((int)$customer->getGroupId());

        foreach ($order->getAddresses() as $address) {
            $address->setCustomerId((int)$customer->getId());
        }
    }

    private function createNewCustomerFromQuote(Quote $quote): ?CustomerInterface
    {
        $customer = $this->customerFactory->create();
        $email = $quote->getCustomerEmail();

        $customer->setWebsiteId((int)$quote->getStore()->getWebsiteId())
            ->setEmail($email)
            ->setFirstname($quote->getBillingAddress()->getFirstname())
            ->setLastname($quote->getBillingAddress()->getLastname())
            ->setGroupId($this->newAccountConfig->getDefaultCustomerGroup((int)$quote->getStoreId()));

        try {
            if ($this->customerExists($email, (int)$customer->getWebsiteId())) {
                return null;
            }
            return $this->customerRepository->save($customer);
        } catch (AlreadyExistsException) {
            // Another request may have registered the email since the lookup. Keep this order a guest order.
            return null;
        } catch (Exception $e) {
            $this->logger->error(
                sprintf('Could not create customer %s from quote: %s', $email, $e->getMessage())
            );
            return null;
        }
    }

    private function customerExists(string $email, int $websiteId): bool
    {
        try {
            $this->customerRepository->get($email, $websiteId);
            return true;
        } catch (NoSuchEntityException) {
            return false;
        }
    }

    private function isCreateAccountChecked(): bool
    {
        return $this->checkoutSession->getData(Checkbox::CREATE_ACCOUNT_ENABLED) ?: false;
    }
}
