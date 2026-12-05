<?php
declare(strict_types=1);

namespace Pratyangi\Web;

use Pratyangi\Http\Request;
use Pratyangi\Http\Response;
use Pratyangi\Support\Logger;
use Pratyangi\Views\ShopInfo;
use Pratyangi\Views\View;

/**
 * The policy pages (POL1 v1.1: the text of policies\*.docx, with the writer's advice removed). The shop's name, address,
 * phone, emails, Grievance Officer and every business decision (dispatch / delivery days, returns, refunds) come from the SHOP_* / policy settings.
 * A page shows the DRAFT note only while one of ITS decisions is still empty. Page text only: no forms, no scripts of its own.
 */
final class PolicyPages
{
    private const COOKIE = 'pf_session';
    /** the date of the policy text (v1.1); POLICY_VERSION names the version a sign-up accepts */
    private const UPDATED = '12 Nov 2026';

    /** @param (\Closure(string):(array<string,mixed>|null))|null $sessionLookup */
    public function __construct(private ?\Closure $sessionLookup = null, private ?Logger $logger = null)
    {
    }

    /** @return array<string,string> path => page key */
    public static function paths(): array
    {
        $paths = ['/privacy' => 'privacy', '/terms' => 'terms', '/refund-policy' => 'refund', '/shipping-policy' => 'shipping', '/payment-policy' => 'payment',
            '/disclaimer' => 'disclaimer', '/contact' => 'contact', '/cookie-policy' => 'cookies', '/cancellation-policy' => 'cancellation', '/exchange-policy' => 'exchange'];
        return ShopInfo::careersEnabled() ? $paths + ['/careers' => 'careers'] : $paths;
    }

    public function show(Request $request, string $key): Response
    {
        [$title, $intro, $sections, $needs] = $this->content($key);
        $draft = array_filter($needs, static fn (string $v): bool => $v === '') !== [];
        $account = $this->account($request->cookie(self::COOKIE));
        $body = View::render('shop/policy', ['account' => $account, 'pageTitle' => $title, 'intro' => $intro, 'sections' => $sections, 'contact' => $key === 'contact', 'draft' => $draft,
            'version' => $key === 'careers' ? '' : 'Version ' . ShopInfo::policyVersion() . ', ' . self::UPDATED]);
        $response = Response::html(View::render('layout', [
            'title' => $title . ' | ' . ShopInfo::brandName(),
            'description' => $title . ' of ' . ShopInfo::legalName() . '.',
            'content' => $body,
            'scripts' => ['site.js', 'bag.js'],
        ]));
        if ($request->cookie(self::COOKIE) !== null) {
            $response->setHeader('Cache-Control', 'private, no-cache')->appendHeader('Vary', 'Cookie'); // the header differs per visitor; no-cache keeps Back instant (NAV1)
        }
        return $response;
    }

    private function account(?string $token): ?HeaderAccount
    {
        if ($token === null || $token === '' || $this->sessionLookup === null) {
            return null;
        }
        try {
            $row = ($this->sessionLookup)($token);
            return is_array($row) ? HeaderAccount::fromRow($row) : null;
        } catch (\Throwable $e) {
            $this->logger?->warn('policy pages: session lookup failed', ['exception' => get_class($e)]);
            return null;
        }
    }

    /**
     * @return array{0:string,1:string,2:list<array{0:string,1:list<string>}>,3:list<string>} title, intro, sections of [heading, paragraphs] (plain text;
     * the view escapes it), and the setting values the page depends on ('' = not decided = DRAFT)
     */
    private function content(string $key): array
    {
        $p = static fn (string $k): string => ShopInfo::policy($k);
        $brand = ShopInfo::brandName();
        $legal = ShopInfo::legalName();
        $email = ShopInfo::email();
        $phone = ShopInfo::phone();
        $site = ShopInfo::siteUrl();
        $g = ShopInfo::grievance();
        $days = (string) ShopInfo::returnWindowDays();
        $operated = $legal !== $brand ? ", operated by {$legal}" : '';
        $contact = ['Email: ' . $email] + ($phone !== '' ? [1 => 'Phone: ' . $phone] : []);
        $needs = [$email]; // every page points to the support email; /contact also needs the address and the Grievance Officer
        $n = static function (array $sections): array { // POL1 v1.1: headings numbered as in the docx
            foreach ($sections as $i => $s) {
                $sections[$i][0] = ($i + 1) . '. ' . $s[0];
            }
            return $sections;
        };
        return match ($key) {
            'privacy' => ['Privacy Policy', 'How we collect, use, store, disclose and protect personal information.', $n([
                ['Introduction', ["{$brand} (\"{$brand}\", \"we\", \"our\" or \"us\"){$operated}, respects the privacy of visitors and customers using {$site}. This policy explains how we collect, use, store, disclose and protect personal information when you browse our website, create an account, place an order or contact us."]],
                ['Information We Collect', ['Depending on how you use the website, we may collect:', [
                    'Identity and contact details: name, email address, mobile number, billing address and shipping address.',
                    'Account details: login credentials and account preferences. Passwords are stored securely using appropriate technical controls.',
                    'Order information: order ID, products purchased, order history, payment status, delivery information, return and refund records.',
                    'Technical information: IP address, browser type, device information, operating system, website usage and cookie data.',
                    'Communications: customer support messages, emails, feedback, reviews and complaints.',
                    'Virtual Try-On information: photographs or images that you choose to upload when using an AI Virtual Try-On feature.',
                ]]],
                ['How We Use Information', ['We may use information to process and deliver orders; manage customer accounts; send order, payment and delivery updates; process returns, exchanges and refunds; respond to enquiries; improve website functionality; prevent fraud; maintain tax, accounting and business records; and send promotional communications where permitted.']],
                ['AI Virtual Try-On', ['If you use an AI Virtual Try-On feature, images you submit are processed to provide that feature and are not used for unrelated purposes without an appropriate lawful basis and notice. Avoid uploading images of other people unless you have authority to do so.', 'When you use AI Try-On, your photo is sent securely to our AI partner (OpenAI) only to create the look you asked for. Pratyangi does not save your photo or the result: they are shown to you and then gone. We keep only a count of how many tries you have used.']],
                ['Payments', ["Online payments are processed through Razorpay or the payment service provider displayed at checkout. Payment credentials are handled through the relevant payment provider. {$brand} does not ask customers to disclose UPI PINs, card PINs, CVVs or OTPs through calls, email or WhatsApp."]],
                ['Sharing Information', ['We share only the information each service needs for its job:', [
                    'Razorpay: takes your payment on its own secure page (order amount and the contact details you give it).',
                    'Shiprocket and the courier partner it assigns: deliver orders and collect returns (your name, address and phone number).',
                    'SMSLogin: sends sign-in codes and order messages by SMS (your mobile number).',
                    'Google: only if you choose "Continue with Google" (it confirms who you are to us).',
                    'BigRock: hosts this website and its database.',
                ], 'We also share information with government or regulatory authorities where legally required. We do not sell customer personal information as a business activity.']],
                ['Cookies and Similar Technologies', ['The website uses only essential cookies for sign-in, the bag, checkout and security. The cookies in use are listed in the Cookie Policy. Browser settings may also be used to manage cookies, although disabling essential cookies can affect website functionality.']],
                ['Data Security', ['We use reasonable technical and organisational safeguards designed to protect personal information against unauthorised access, disclosure, alteration, misuse or loss. No internet transmission or electronic storage system can be guaranteed to be completely secure.']],
                ['Data Retention', ['Information is retained for as long as reasonably necessary for order fulfilment, customer support, tax and accounting obligations, fraud prevention, legal compliance and dispute resolution. Records may be retained for legally required periods even after an account is closed.']],
                ['Privacy Requests and Rights', ["Subject to applicable law and the provisions in force at the relevant time, customers may request access to information, correction of inaccurate information, erasure where appropriate, withdrawal of consent where processing relies on consent, information about processing and grievance redressal. Requests may be sent to {$email}. We may need to verify the requester's identity before acting.", ['before' => 'Signed-in customers can also do this themselves under Account > Privacy: ', 'text' => 'Download my data', 'href' => '/account/privacy', 'after' => ' gives you one file with your profile, addresses, offer choices, the policy versions you accepted and your orders.'], ['before' => '', 'text' => 'Delete my account', 'href' => '/account/privacy', 'after' => ' deletes your profile, addresses, sign-in methods and offer choices after a confirmation code. Past orders are kept because tax law requires it, with your name, phone number and street address removed.']]],
                ['Marketing', ['Promotional communications may be sent where permitted. Customers can opt out using an unsubscribe mechanism or by contacting us. Necessary transactional, security and account messages may still be sent.']],
                ['Third-Party Websites', ['Links to third-party websites are provided for convenience. Their privacy practices are governed by their own policies.']],
                ['Children', ['The website is not intended to knowingly collect personal information from children in circumstances where legally required parental or guardian consent has not been obtained. We will take appropriate steps if we become aware of unlawful collection.']],
                ['Changes', ['We may update this policy to reflect changes in our business, technology or legal requirements. The revised version will be published on this page with an updated date.']],
                ['Contact', array_merge([$brand . ($operated !== '' ? ', operated by ' . $legal : '')], $contact, ['Website: ' . $site])],
            ]), $needs],
            'terms' => ['Terms & Conditions', 'The terms that govern your use of this website and your orders.', $n([
                ['Introduction', ["These Terms govern access to and use of {$site}, operated under the brand {$brand}" . ($operated !== '' ? " by {$legal}" : '') . '. By using the website or placing an order, you agree to these Terms, subject to rights that cannot be waived under applicable law.']],
                ['Eligibility', ['You must be legally capable of entering into a binding contract under Indian law to place an order. Where a person is not legally competent to contract, use must be through a parent or legal guardian as applicable.']],
                ['Products and Descriptions', ['We make reasonable efforts to display accurate product descriptions, photographs, colours, prices and specifications. Colours may appear different due to screen settings and lighting. Handwoven or handcrafted products may have natural variations in texture, weave or appearance. Such variations do not excuse a material difference between the product supplied and its description.']],
                ['Pricing and Taxes', ['Prices are displayed in Indian Rupees (INR). Applicable taxes and delivery charges will be disclosed on the product page or at checkout. The final payable amount will be shown before the customer confirms payment.']],
                ['Orders and Acceptance', ['An order confirmation indicates receipt of an order. Processing and dispatch are subject to successful payment verification, product availability and reasonable order validation. If an order cannot be fulfilled, we will notify the customer and refund amounts paid as required.']],
                ['Payments', ["Orders are currently prepaid through Razorpay and the payment methods enabled at checkout. Cash on Delivery (COD) is currently unavailable. If COD is introduced later, the website will be updated with the applicable conditions. Never share UPI PINs, card PINs or OTPs with anyone claiming to represent {$brand}."]],
                ['Shipping and Delivery', ['Shipping is coordinated through Shiprocket and the courier partner assigned to the shipment. Delivery estimates may vary by destination and logistics conditions. See the Shipping and Delivery Policy.']],
                ['Cancellation, Returns and Refunds', ["Cancellation may be requested before dispatch. Eligible products may be requested for return within {$days} calendar days from delivery, subject to the Return and Refund Policy. Defective, damaged, incorrect or materially misdescribed products will be handled in accordance with applicable law."]],
                ['Customer Accounts', ['Customers must keep login credentials confidential and notify us of suspected unauthorised access. We may restrict access where reasonably necessary to protect security, prevent fraud or address misuse.']],
                ['Intellectual Property', ["Website content, including logos, branding, photographs, text, graphics, videos and design, is owned by or licensed to {$brand} or the relevant rights holder. Unauthorised reproduction, distribution or commercial use is prohibited."]],
                ['Prohibited Activities', ['Users must not use the website unlawfully, attempt unauthorised access, upload malicious code, interfere with website operations, submit fraudulent orders, misuse promotions or infringe intellectual property rights.']],
                ['Third-Party Services', ['The website may integrate payment, shipping, analytics, communication and other third-party services. Their separate terms and privacy policies may apply.']],
                ['Liability', ["Nothing in these Terms excludes or restricts any right, remedy, warranty or liability that cannot lawfully be excluded under Indian law. To the extent permitted by law, {$brand} is not responsible for indirect losses arising from circumstances beyond its reasonable control."]],
                ['Force Majeure', ['We are not responsible for delays caused by events beyond reasonable control, such as natural disasters, severe weather, transport disruptions or government restrictions. This clause does not remove mandatory consumer rights or refund obligations.']],
                ['Governing Law and Disputes', ['These Terms are governed by Indian law. Disputes may be taken to competent courts, commissions or authorities having jurisdiction under applicable law.']],
                ['Contact', array_merge($contact, ['Website: ' . $site])],
            ]), $needs],
            'shipping' => ['Shipping & Delivery Policy', 'How we process, ship and deliver orders.', $n([
                ['Overview', ["{$brand} aims to deliver orders safely to serviceable locations in India. Shipping coordination is handled through Shiprocket, which may allocate a courier partner for each shipment."]],
                ['Order Processing', ['Orders are generally processed ' . ($p('DISPATCH_DAYS') !== '' ? 'within ' . $p('DISPATCH_DAYS') . ' working days ' : '') . 'after successful payment verification. Processing may take longer during promotions, public holidays, high order volumes, stock delays or unforeseen operational disruptions. If a significant delay occurs, we will endeavour to inform the customer.']],
                ['Delivery Estimates', [($p('DELIVERY_DAYS') !== '' ? 'The estimated delivery period is generally ' . $p('DELIVERY_DAYS') . ' working days after dispatch. This is an estimate, not a guaranteed delivery date. ' : '') . 'Actual delivery depends on destination pincode, courier serviceability and logistics conditions.']],
                ['Shipping Charges', [ShopInfo::shippingRuleText() . 'Applicable shipping charges, if any, will be shown at checkout before payment. Free-shipping offers are subject to the conditions displayed when the order is placed. No undisclosed delivery charge will be added after order confirmation.']],
                ['Courier and Tracking', ["Shiprocket coordinates shipping and may allocate a suitable courier partner. After dispatch, customers may receive shipment confirmation and tracking information. Tracking updates depend on the courier partner's systems."]],
                ['Delivery Address', ['Customers must provide a complete and accurate recipient name, mobile number, house/building number, street/locality, city, state and PIN code. Incorrect or incomplete information may cause delays or failed delivery.']],
                ['Failed Delivery', ['If delivery cannot be completed because the address is incorrect, the recipient is unavailable or delivery attempts fail, the courier may return the shipment to origin. Customers should contact support promptly after receiving a failed-delivery notification. Refund or reshipment arrangements will be assessed in light of the circumstances and applicable law.']],
                ['Damaged or Tampered Packages', ['If a package appears damaged, opened or tampered with, customers should photograph it, preserve the packaging and contact support promptly. An unboxing video may assist an investigation but its absence will not automatically remove statutory consumer rights.']],
                ['Delayed or Missing Shipments', ['For a shipment delayed beyond its estimate, contact support with the order number. We will coordinate with Shiprocket and the assigned courier partner to investigate.']],
                ['Shipping Territory', ['Domestic shipping within India is offered subject to pincode serviceability. International shipping is not currently offered unless expressly enabled and confirmed at checkout.']],
                ['Contact', $contact],
            ]), $needs],
            'cancellation' => ['Cancellation Policy', 'When and how an order can be cancelled.', $n([
                ['Cancellation Before Dispatch', ["Customers may request cancellation before an order is dispatched. Email {$email} with the order ID, registered mobile number and cancellation request. A request is not effective until acknowledged by our support team."]],
                ['Cancellation After Dispatch', ['Once an order has been handed to the courier partner, cancellation through the normal order-processing system may no longer be possible. Contact support for assistance. If the shipment has already been dispatched, the return process may be available after delivery.']],
                ['Refund for Approved Cancellations', ['If a cancellation is approved and payment has been received, the eligible amount will be refunded through the original payment method, subject to payment-provider and bank processing times.']],
                ["Cancellation by {$brand}", ['We may cancel an order if a product is unavailable, payment verification fails, a material listing or pricing error occurs, there is reasonable evidence of fraud, or the order cannot be fulfilled for operational or legal reasons. We will notify the customer and refund amounts paid for an unfulfilled order as applicable.']],
                ['Cancellation Charges', ['No cancellation charge will be imposed unless permitted by applicable law and properly disclosed. Any cancellation terms will be applied fairly and consistently.']],
                ['Contact', $contact],
            ]), $needs],
            'refund' => ['Return and Refund Policy', 'When you can return a product and how refunds work.', $n([
                ['Return Window', ["{$brand} accepts return requests for eligible products within {$days} calendar days from the date of delivery. The request must be submitted within this period. This policy applies to products purchased directly through {$site}."]],
                ['Change-of-Mind Returns', ['A product may be eligible for a change-of-mind return if:', [
                    "The request is made within {$days} calendar days of delivery.",
                    'The product is unused and unwashed.',
                    'It has not been altered, stitched, damaged or misused.',
                    'Original tags and packaging are retained where supplied.',
                    'It is returned in its original condition.',
                    'The order can be verified using the order ID or invoice.',
                ], 'Customers may reasonably inspect a product after delivery.']],
                ['Defective, Damaged, Incorrect or Misdescribed Products', ['If a customer receives a damaged, defective or incorrect product, a product materially different from its description, or an order with missing components, the customer should report the issue as soon as reasonably possible' . ($p('DAMAGE_REPORT_HOURS') !== '' ? ', preferably within ' . $p('DAMAGE_REPORT_HOURS') . ' hours of delivery' : '') . '. Please provide the order ID, a description and clear photographs. An unboxing video may help but is not an absolute condition for statutory remedies. We will assess the claim and provide an appropriate remedy, which may include replacement, exchange, repair where appropriate or refund as required by the circumstances and applicable law. ' . ($p('DAMAGE_REPORT_HOURS') !== '' ? 'The ' . $p('DAMAGE_REPORT_HOURS') . '-hour request' : 'Reporting early') . ' is intended to assist investigation and does not extinguish statutory rights.']],
                ['Change-of-Mind Exclusions', ['Change-of-mind returns may be declined if a product has been worn, washed, used, altered, stitched or damaged after delivery, or if essential tags/components are missing. These restrictions do not apply to the extent they would unlawfully restrict remedies for defective, incorrect, misrepresented or otherwise legally non-conforming products.']],
                ['How to Request a Return', ["Email {$email} with the order ID, product name, reason for return, supporting photographs where relevant and a contact number. Our support team will review the request and provide return instructions. Do not send products to an address before receiving instructions."]],
                ['Return Shipping Charges', ["For approved change-of-mind returns, the customer may be responsible for reasonable return shipping costs, which will be communicated before the return is arranged. For eligible defective, damaged, incorrect or misdescribed products, {$brand} will bear reasonable return shipping costs or arrange a suitable collection, as required by law."]],
                ['Inspection', ['Returned products may be inspected after receipt. If an item does not meet disclosed eligibility requirements for a change-of-mind return, we will explain the reason and discuss next steps. Inspection will not be used to deny remedies required by law.']],
                ['Refund Processing', ['Once a return is approved, refunds are generally initiated' . ($p('REFUND_DAYS') !== '' ? ' within ' . $p('REFUND_DAYS') . ' working days' : '') . '. Refunds will normally be made through the original payment method. The time for funds to appear depends on the bank or payment provider.']],
                ['Partial Returns', ['Where only part of an order is eligible for return, the refund may be limited to the eligible product and applicable charges. Any deduction must be lawful and explained to the customer.']],
                ['Exchanges', ['Customers seeking a different product or variant should refer to the Exchange Policy. Exchange availability depends on stock and operational capability.']],
                ['Contact', $contact],
            ]), $needs],
            'exchange' => ['Exchange Policy', 'When and how a product can be exchanged.', $n([
                ['Exchange Window', ["Customers may request an exchange within {$days} calendar days from delivery, subject to product condition, availability and verification of the original order."]],
                ['Eligible Requests', ['Exchange requests may be considered for eligible product or variant changes, and for damaged, defective or incorrect products. Nothing in this policy limits remedies required by applicable consumer law.']],
                ['Product Condition', ['For change-of-mind exchanges, the product must be unused, unwashed and unaltered, with original tags and packaging where supplied. Defective or incorrect products will be handled in accordance with applicable law.']],
                ['Availability', ['Exchanges depend on stock availability. If the requested replacement is unavailable, we may discuss an alternative or refund, as appropriate.']],
                ['Shipping', ["For change-of-mind exchanges, applicable shipping charges will be communicated before processing. For eligible defective or incorrect products, {$brand} will arrange or bear reasonable return and replacement shipping costs as required by law."]],
                ['Request Process', ["Email {$email} with the order ID, product name, reason for exchange, requested replacement (if known) and supporting photographs where relevant. Wait for instructions before sending the product."]],
                ['Contact', $contact],
            ]), $needs],
            'cookies' => ['Cookie Policy', "How {$brand} uses cookies and similar technologies.", $n([
                ['Introduction', ["This policy explains how {$brand} uses cookies and similar technologies on {$site}."]],
                ['What Are Cookies?', ['Cookies are small text files stored on a browser or device when a website is visited. They can help maintain sessions, remember preferences and understand how visitors use a website.']],
                ['Cookies We Use', ['We use only essential cookies. We do not use analytics, advertising or tracking cookies.', 'The cookies on this website:', [
                    'pf_session: keeps you signed in; lasts up to 30 days or until you sign out.',
                    'pf_counts: shows how many items are in your bag and wishlist; lasts 12 months.',
                    'pf_consent: remembers that you saw this notice; lasts 6 months.',
                    'Local storage: your bag, wishlist, recently viewed sarees and recent searches are kept in your own browser. Checkout steps (coupon, address, payment) are kept in this browser tab only and cleared when you close it.',
                ]]],
                ['Third-Party Cookies', ["Our payment provider may set its own cookies only at checkout, when you pay; they are needed to process the payment securely and follow the provider's policy. When Google sign-in is switched on, the sign-in and sign-up pages load Google's button, and Google may set its own cookies there."]],
                ['Managing Cookies', ['Customers may manage cookies through browser settings and the "Cookie settings" control in the footer. Blocking essential cookies may stop sign-in, the bag or checkout from working. If we ever add non-essential cookies, we will ask first and you can reject them.']],
                ['Changes', ['We may update this policy as website technology and services change.']],
                ['Contact', ['Email: ' . $email]],
            ]), $needs],
            'payment' => ['Payment & Fraud Prevention Policy', 'How you can pay, and how we protect payments.', $n([
                ['Accepted Payment Methods', ["{$brand} currently accepts prepaid online payments through Razorpay and the payment methods enabled at checkout. Available methods may include UPI, debit cards, credit cards, net banking, wallets and other options supported at checkout. Actual availability is determined by the checkout page."]],
                ['Cash on Delivery', ['Cash on Delivery (COD) is currently unavailable. Orders must be paid online before processing. If COD is introduced in the future, the website will be updated with the applicable conditions.']],
                ['Payment Confirmation', ['An order is treated as paid only after confirmation is received through the payment gateway or authorised payment process. If money is debited but the order is not confirmed, contact support with the transaction reference.']],
                ['Payment Security', ["Payments are processed through Razorpay and its supported banking/payment networks. Never share OTPs, UPI PINs, card PINs or passwords with anyone claiming to represent {$brand}. {$brand} will not ask customers to disclose these credentials through calls, messages or emails."]],
                ['Failed or Pending Transactions', ['If a transaction fails or remains pending, check the bank or payment provider status before attempting another payment. If an amount is debited for an unsuccessful order, contact support. We will investigate and coordinate an appropriate reversal or refund.']],
                ['Fraud Prevention', ['We may review orders where there are reasonable indications of unauthorised payment activity, suspicious transaction patterns, false customer details, duplicate or fraudulent orders, or misuse of discounts and promotional benefits. An order may be held for verification or cancelled where legally justified. Amounts paid for orders we cannot fulfil will be refunded as applicable.']],
                ['Refunds', ['Approved refunds are processed under the Return and Refund Policy and applicable payment-provider procedures.']],
                ['Reporting Suspicious Activity', ["Report suspicious communication or transactions to {$email}."]],
            ]), $needs],
            'disclaimer' => ['Disclaimer', 'The limits of the information on this website.', $n([
                ['Website Information', ["{$brand} makes reasonable efforts to maintain accurate product information, prices, photographs and website content. If a material error is identified, we will take appropriate steps to correct it and notify affected customers where necessary."]],
                ['Product Appearance', ['Sarees may have natural differences in weaving patterns, texture, colour tones, handcrafted details and fabric characteristics. Screen brightness, device settings, lighting and photography may also cause minor colour differences. These statements do not excuse supplying a product materially different from its description.']],
                ['Product Availability', ['Availability may change due to stock movement, supplier availability or demand. Customers will be notified if an order cannot be fulfilled.']],
                ['AI Virtual Try-On', ['AI Virtual Try-On, if offered, is a visual assistance feature. Generated images are illustrative and may not perfectly represent actual fabric texture, exact colour, draping, dimensions or final appearance. Customers should review actual product descriptions and photographs before purchasing. Image processing is explained in the Privacy Policy.']],
                ['External Links', ["The website may link to third-party services. {$brand} does not control external websites and is not responsible for their content or policies."]],
                ['Legal Rights', ['Nothing in this Disclaimer excludes any consumer right, statutory warranty, product liability or remedy that cannot legally be excluded under Indian law.']],
                ['Contact', ['Email: ' . $email]],
            ]), $needs],
            'careers' => ['Careers', 'Work with us.', [
                ['Open positions', ['There are no open positions right now.']],
                ['Get in touch', ['If you would like to work with us in future, email info@pratyangi.com with your details.']],
            ], []],
            // sections 1 (Customer Support) and 2 (Grievance Officer) are the contact list in the view; these continue from 3
            default => ['Contact and Grievance Redressal', "{$brand} provides support for orders, payments, delivery, returns, refunds and product-related questions.", [
                ['3. How to Submit a Complaint', ['Please provide your name, contact details, order ID (if applicable), a clear description of the complaint and supporting documents or photographs where available.']],
                ['4. Acknowledgement and Resolution', ['We acknowledge complaints within 48 hours and resolve them within one month of receiving them.']],
                ['5. Escalation', ['If you are not satisfied with the response, you may pursue remedies available under applicable Indian consumer protection laws, including approaching the National Consumer Helpline or the appropriate Consumer Disputes Redressal Commission.', 'National Consumer Helpline: https://consumerhelpline.gov.in, telephone 1915.']],
                ['6. Updates', ['This policy may be updated to reflect changes in applicable law and customer-support processes.']],
            ], array_merge($needs, [ShopInfo::address(), $phone, $g['name'], $p('SHOP_GRIEVANCE_DESIGNATION'), $g['email'], $g['phone']])],
        };
    }

}
