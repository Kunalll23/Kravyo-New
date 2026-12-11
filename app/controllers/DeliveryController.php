<?php
/**
 * Kravyo — Delivery Partner Controller
 * Handles delivery partner dashboard, order management, and delivery workflow.
 */

require_once APP_PATH . '/models/DeliveryPartner.php';
require_once APP_PATH . '/models/Order.php';
require_once APP_PATH . '/models/OrderItem.php';

class DeliveryController extends Controller {

    private DeliveryPartner $partnerModel;
    private Order $orderModel;

    public function __construct() {
        $this->partnerModel = new DeliveryPartner();
        $this->orderModel   = new Order();
    }

    // ─── Authentication ──────────────────────────────────────────────────────

    /**
     * Show delivery partner login form
     * GET /delivery/login
     */
    public function showLoginForm(): void {
        $this->render('delivery/login', ['title' => 'Delivery Partner Login'], 'public_portal');
    }

    /**
     * Process delivery partner login
     * POST /delivery/login
     */
    public function login(): void {
        Middleware::verifyCsrf();

        require_once APP_PATH . '/models/DeliveryUser.php';
        $userModel = new DeliveryUser();

        $email    = strtolower(trim($_POST['email'] ?? ''));
        $password = $_POST['password'] ?? '';

        if (empty($email) || empty($password)) {
            Session::setFlash('danger', 'Please enter both email and password.');
            $this->redirect('/delivery/login');
            return;
        }

        $user = $userModel->findByEmail($email);

        if (!$user || !$userModel->verifyPassword($password, $user['password_hash'])) {
            Session::setFlash('danger', 'Invalid email or password.');
            $this->redirect('/delivery/login');
            return;
        }

        if ($user['role'] !== ROLE_DELIVERY) {
            Session::setFlash('danger', 'This account is not a delivery partner account.');
            $this->redirect('/delivery/login');
            return;
        }

        if ($user['status'] !== 'active') {
            Session::setFlash('danger', 'Your account is currently <strong>' . sanitize($user['status']) . '</strong>. Please contact support.');
            $this->redirect('/delivery/login');
            return;
        }

        // Check verification status
        $partner = $this->partnerModel->findByUserId((int)$user['id']);
        if (!$partner || $partner['verification_status'] !== DELIVERY_VERIFICATION_APPROVED) {
            $statusMsg = $partner ? $partner['verification_status'] : 'not found';
            Session::setFlash('warning', 'Your delivery partner account is <strong>' . sanitize($statusMsg) . '</strong>. Please wait for admin approval.');
            $this->redirect('/delivery/login');
            return;
        }

        // Switch to delivery session context
        Session::switchToRole(ROLE_DELIVERY);

        Session::set('user_id',   (int)$user['id']);
        Session::set('user_name', $user['full_name']);
        Session::set('user_role', ROLE_DELIVERY);
        Session::set('delivery_partner_id', (int)$partner['id']);

        // Force offline upon login so they have to manually toggle it
        $this->partnerModel->toggleOnlineStatus((int)$partner['id'], 0);

        Session::setFlash('success', 'Welcome back, ' . sanitize($user['full_name']) . '!');
        $this->redirect('/delivery/dashboard');
    }

    /**
     * Show delivery partner registration form
     * GET /delivery/register
     */
    public function showRegisterForm(): void {
        $this->render('delivery/register', ['title' => 'Register as Delivery Partner'], 'public_portal');
    }

    /**
     * Process delivery partner registration
     * POST /delivery/register
     */
    public function register(): void {
        Middleware::verifyCsrf();

        require_once APP_PATH . '/models/DeliveryUser.php';
        $userModel = new DeliveryUser();

        $fullName  = sanitize(trim($_POST['full_name'] ?? ''));
        $email     = strtolower(trim($_POST['email'] ?? ''));
        $phone     = sanitize(trim($_POST['phone'] ?? ''));
        $rawCity   = trim($_POST['city'] ?? '');
        $city = sanitize($rawCity);
        if (strcasecmp($city, 'bengaluru') === 0 || strcasecmp($city, 'bangalore (bengaluru)') === 0) {
            $city = 'Bangalore';
        }
        if (empty($city)) {
            $city = 'Surat';
        }
        $password  = $_POST['password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';
        $vehicleType    = sanitize(trim($_POST['vehicle_type'] ?? 'scooter'));
        $vehicleNumber  = sanitize(trim($_POST['vehicle_number'] ?? ''));
        $licenseNumber  = sanitize(trim($_POST['driving_license_number'] ?? ''));

        // Validation
        if (empty($fullName) || empty($email) || empty($phone) || empty($password) || empty($confirmPassword) || empty($vehicleNumber) || empty($licenseNumber)) {
            Session::setFlash('danger', 'All fields are required.');
            $this->redirect('/delivery/register');
            return;
        }

        if ($password !== $confirmPassword) {
            Session::setFlash('danger', 'Passwords do not match. Please re-enter.');
            $this->redirect('/delivery/register');
            return;
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Session::setFlash('danger', 'Please enter a valid email address.');
            $this->redirect('/delivery/register');
            return;
        }

        if (strlen($password) < 6) {
            Session::setFlash('danger', 'Password must be at least 6 characters.');
            $this->redirect('/delivery/register');
            return;
        }

        if (!preg_match('/^[6-9][0-9]{9}$/', $phone)) {
            Session::setFlash('danger', 'Please enter a valid 10-digit Indian mobile number.');
            $this->redirect('/delivery/register');
            return;
        }

        require_once APP_PATH . '/models/Customer.php';
        require_once APP_PATH . '/models/Chef.php';
        $customerModel = new Customer();
        $chefModel     = new Chef();

        if ($userModel->findByEmail($email) || $customerModel->findByEmail($email) || $chefModel->findByEmail($email)) {
            Session::setFlash('danger', 'This email address is already registered on Kravyo.');
            $this->redirect('/delivery/register');
            return;
        }

        if ($userModel->findByPhone($phone) || $customerModel->findByPhone($phone) || $chefModel->findByPhone($phone)) {
            Session::setFlash('danger', 'This phone number is already registered on Kravyo.');
            $this->redirect('/delivery/register');
            return;
        }

        $validVehicleTypes = ['bicycle', 'scooter', 'motorcycle', 'car'];
        if (!in_array($vehicleType, $validVehicleTypes)) {
            $vehicleType = 'scooter';
        }

        // Strict validation for Vehicle Number & Driving License
        $normVehicle = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $vehicleNumber));
        $normLicense = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $licenseNumber));

        if ($vehicleType === 'bicycle') {
            $vehicleNumber = 'N/A';
            $isAadhaar = (strlen($normLicense) === 12 && ctype_digit($normLicense));
            $isNA      = in_array($normLicense, ['NA', 'NOTAPPLICABLE', 'NONE']);
            if (!$isAadhaar && !$isNA) {
                Session::setFlash('danger', 'For bicycles, please enter "N/A" or a valid 12-digit Aadhaar number for Driving License.');
                $this->redirect('/delivery/register');
                return;
            }
            if ($isNA) {
                $licenseNumber = 'N/A';
            }
        } else {
            // Standard Indian vehicle registration format (e.g. GJ05AB1234 or Bharat series 22BH1234AA)
            $vehiclePattern = '/^([A-Z]{2}[0-9]{1,2}[A-Z]{1,3}[0-9]{1,4}|[0-9]{2}BH[0-9]{4}[A-Z]{1,2})$/';
            if (!preg_match($vehiclePattern, $normVehicle)) {
                Session::setFlash('danger', 'Invalid Vehicle Number format. Please enter a valid Indian vehicle number (e.g., GJ 05 AB 1234 or MH01AB1234).');
                $this->redirect('/delivery/register');
                return;
            }

            // Standard Indian Driving License format: State(2) + RTO(2) + Year(4) + Number(4-7), or legacy (13-16 chars)
            $licensePattern = '/^([A-Z]{2}[0-9]{2}(?:19|20)[0-9]{2}[0-9]{4,7}|[A-Z]{2}[0-9]{11,14})$/';
            if (!preg_match($licensePattern, $normLicense)) {
                Session::setFlash('danger', 'Invalid Driving License format. Please enter a valid Indian Driving License number (e.g., GJ0520200012345 or DL-04-2018-0001234).');
                $this->redirect('/delivery/register');
                return;
            }
        }

        try {
            require_once APP_PATH . '/models/EmailVerification.php';
            $emailVerModel = new EmailVerification();

            $passwordHash = password_hash($password, PASSWORD_DEFAULT);

            $userData = [
                'full_name'              => $fullName,
                'email'                  => $email,
                'phone'                  => $phone,
                'city'                   => $city,
                'password_hash'          => $passwordHash,
                'role'                   => ROLE_DELIVERY,
                'vehicle_type'           => $vehicleType,
                'vehicle_number'         => $vehicleNumber,
                'driving_license_number' => $licenseNumber,
            ];

            // Generate OTP
            $plainOtp = $emailVerModel->generateOtp();

            // Store in pending_registrations table
            $emailVerModel->storePendingRegistration($userData, $plainOtp);

            // Send verification email
            $emailSent = $emailVerModel->sendVerificationEmail(
                $email,
                $fullName,
                $plainOtp
            );

            // Switch to public/customer session context so /verify-email receives the pending email & flash
            Session::switchToRole(ROLE_CUSTOMER);

            // Store pending email in session and root cookie for verify-email screen
            Session::set('_pending_verification_email', $email);
            setcookie('kravyo_pending_email', $email, time() + 3600, '/', '', false, true);

            if ($emailSent) {
                $masked = substr($email, 0, 2) . '***@' . explode('@', $email)[1];
                Session::setFlash('success',
                    'OTP is sent to your email (' . sanitize($masked) . '). Please check your inbox.'
                );
            } else {
                Session::setFlash('warning',
                    'Could not send verification email. Your test OTP is: <strong>' . $plainOtp . '</strong>'
                );
            }

            $this->redirect('/verify-email');
            return;

        } catch (\Exception $e) {
            error_log('[Kravyo Delivery] Registration error: ' . $e->getMessage());
            Session::setFlash('danger', 'An error occurred during registration. Please try again.');
            $this->redirect('/delivery/register');
        }
    }

    /**
     * Logout delivery partner
     * POST /delivery/logout
     */
    public function logout(): void {
        Middleware::verifyCsrf();
        Session::destroyRole(ROLE_DELIVERY);
        redirect('/delivery/login');
    }

    // ─── Dashboard ───────────────────────────────────────────────────────────

    /**
     * Delivery Partner Dashboard
     * GET /delivery/dashboard
     */
    public function dashboard(): void {
        Middleware::deliveryAuth();

        $partnerId = (int) Session::get('delivery_partner_id');
        $partner   = $this->partnerModel->findWithUser($partnerId);

        if ($partner && (int)$partner['is_online'] === 1) {
            $this->partnerModel->touchHeartbeat($partnerId);
        }

        $activeOrders     = $this->orderModel->findActiveDeliveries($partnerId);
        $completedCount   = $this->orderModel->countCompletedDeliveries($partnerId);
        $totalEarnings    = $this->orderModel->getDeliveryEarnings($partnerId);

        require_once APP_PATH . '/models/Kitchen.php';
        $kitchenModel = new Kitchen();
        $city = $partner['city'] ?? 'Surat';
        $cityKitchens = $kitchenModel->findApprovedByCity($city);

        $this->render('delivery/dashboard', [
            'title'          => 'Delivery Dashboard',
            'partner'        => $partner,
            'activeOrders'   => $activeOrders,
            'completedCount' => $completedCount,
            'totalEarnings'  => $totalEarnings,
            'cityKitchens'   => $cityKitchens,
        ]);
    }

    /**
     * Toggle online/offline status
     * POST /delivery/toggle-status
     */
    public function toggleStatus(): void {
        Middleware::deliveryAuth();
        Middleware::verifyCsrf();

        $partnerId = (int) Session::get('delivery_partner_id');
        $partner   = $this->partnerModel->find($partnerId);

        if ($partner) {
            $newStatus = $partner['is_online'] ? 0 : 1;
            $this->partnerModel->toggleOnlineStatus($partnerId, $newStatus);
            if ($newStatus === 1) {
                $this->partnerModel->touchHeartbeat($partnerId);
                
                // Instantly ping for any active broadcasts in their city
                require_once APP_PATH . '/services/DispatchService.php';
                $dispatchService = new DispatchService();
                $dispatchService->pingNewRiderForActiveBroadcasts($partnerId, $partner['city'] ?? 'Surat');
            }
            $label = $newStatus ? 'Online' : 'Offline';
            Session::setFlash('success', 'You are now <strong>' . $label . '</strong>.');
        }

        $this->redirect('/delivery/dashboard');
    }

    /**
     * Update delivery partner live GPS location via AJAX
     * POST /delivery/location/update
     */
    public function updateLocation(): void {
        Middleware::deliveryAuth();
        Middleware::verifyCsrf();

        header('Content-Type: application/json');

        $partnerId = (int) Session::get('delivery_partner_id');
        $lat = filter_input(INPUT_POST, 'latitude', FILTER_VALIDATE_FLOAT);
        $lng = filter_input(INPUT_POST, 'longitude', FILTER_VALIDATE_FLOAT);

        if ($lat === false || $lng === false || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            echo json_encode(['success' => false, 'message' => 'Invalid coordinates.']);
            return;
        }

        // Update database
        $db = Database::getInstance();
        $sql = "UPDATE delivery_partners 
                SET current_latitude = :lat, current_longitude = :lng, location_updated_at = NOW() 
                WHERE id = :id";
        $stmt = $db->prepare($sql);
        $stmt->execute(['lat' => $lat, 'lng' => $lng, 'id' => $partnerId]);

        // Phase 9: Real-Time WebSockets Push
        require_once APP_PATH . '/../core/PusherService.php';
        $pusher = new PusherService();
        $pusher->trigger("delivery-partner-{$partnerId}", 'location_update', [
            'latitude' => $lat,
            'longitude' => $lng
        ]);

        echo json_encode(['success' => true, 'message' => 'Location updated.']);
    }

    /**
     * Set dummy/demo location for testing cascade matching
     * POST /delivery/set-dummy-location
     */
    public function setDummyLocation(): void {
        Middleware::deliveryAuth();
        Middleware::verifyCsrf();

        header('Content-Type: application/json');

        $partnerId = (int) Session::get('delivery_partner_id');
        $lat = filter_input(INPUT_POST, 'latitude', FILTER_VALIDATE_FLOAT);
        $lng = filter_input(INPUT_POST, 'longitude', FILTER_VALIDATE_FLOAT);

        if ($lat === false || $lng === false || $lat < -90 || $lat > 90 || $lng < -180 || $lng > 180) {
            echo json_encode(['success' => false, 'message' => 'Invalid coordinates.']);
            exit;
        }

        // Update database with custom testing coordinates and fresh heartbeat
        $db = Database::getInstance();
        $sql = "UPDATE delivery_partners 
                SET current_latitude = :lat, current_longitude = :lng, 
                    location_updated_at = NOW(), last_seen_at = NOW() 
                WHERE id = :id";
        $stmt = $db->prepare($sql);
        $stmt->execute(['lat' => $lat, 'lng' => $lng, 'id' => $partnerId]);

        echo json_encode([
            'success'   => true, 
            'message'   => 'Dummy location saved successfully.',
            'latitude'  => $lat,
            'longitude' => $lng
        ]);
        exit;
    }

    /**
     * Reset location to live device GPS
     * POST /delivery/reset-location
     */
    public function resetLocation(): void {
        Middleware::deliveryAuth();
        Middleware::verifyCsrf();

        header('Content-Type: application/json');

        $partnerId = (int) Session::get('delivery_partner_id');
        $this->partnerModel->touchHeartbeat($partnerId);

        echo json_encode([
            'success' => true,
            'message' => 'Dummy location cleared. Live device GPS restored.'
        ]);
        exit;
    }

    // ─── Broadcast Dispatch Methods (Phase 12) ───────────────────────────────

    public function getOffers(): void {
        Middleware::deliveryAuth();
        $partnerId = (int) Session::get('delivery_partner_id');
        
        require_once APP_PATH . '/services/DispatchService.php';
        require_once APP_PATH . '/models/DeliveryOffer.php';
        $offerModel = new DeliveryOffer();
        
        // Touch heartbeat
        $this->partnerModel->touchHeartbeat($partnerId);
        
        // Sweep expired before getting current
        $dispatchService = new DispatchService();
        $dispatchService->sweepExpired();
        
        $offers = $offerModel->getPendingForPartner($partnerId);
        
        header('Content-Type: application/json');
        
        $results = [];
        foreach ($offers as $offer) {
            $offerModel->touchSeen($offer['order_id'], $partnerId);
            $results[] = [
                'order_id'         => (int) $offer['order_id'],
                'order_number'     => $offer['order_number'],
                'kitchen_name'     => $offer['kitchen_name'],
                'kitchen_address'  => $offer['kitchen_address'],
                'customer_address' => $offer['delivery_address'] . ', ' . $offer['delivery_city'],
                'total_amount'     => $offer['total_amount'],
                'offer_type'       => $offer['offer_type'] ?? 'cascade',
                'dispatch_status'  => $offer['dispatch_status'] ?? 'cascading',
                'round'            => (int) ($offer['round'] ?? 1),
                'expires_in'       => (int) ($offer['seconds_left'] ?? 25)
            ];
        }
        
        echo json_encode(['offers' => $results]);
    }

    public function acceptOffer(): void {
        Middleware::deliveryAuth();
        Middleware::verifyCsrf();
        $partnerId = (int) Session::get('delivery_partner_id');
        $orderId = (int) ($_POST['order_id'] ?? 0);
        
        require_once APP_PATH . '/services/DispatchService.php';
        require_once APP_PATH . '/models/DeliveryOffer.php';
        $dispatchService = new DispatchService();
        
        $claimed = $dispatchService->claim($orderId, $partnerId);
        
        $redirectUrl = '/delivery/dashboard';
        $order = (new Order())->find($orderId);
        if ($order && !empty($order['order_number']) && str_starts_with($order['order_number'], 'RUN-')) {
            $runCode = substr($order['order_number'], 4);
            $db = Database::getInstance();
            $stmt = $db->prepare("SELECT id FROM delivery_runs WHERE run_code = ? LIMIT 1");
            $stmt->execute([$runCode]);
            $runId = $stmt->fetchColumn();
            if ($runId) {
                $redirectUrl = '/delivery/run/' . $runId;
            }
        }

        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
            header('Content-Type: application/json');
            echo json_encode([
                'success' => $claimed, 
                'message' => $claimed ? 'Accepted!' : 'Taken by another rider',
                'redirect_url' => url($redirectUrl)
            ]);
            exit;
        }

        if ($claimed) {
            Session::setFlash('success', 'Batch run accepted! Review your sequential customer stops.');
            $this->redirect($redirectUrl);
            return;
        } else {
            Session::setFlash('danger', 'Taken by another rider.');
        }
        $this->redirect('/delivery/dashboard');
    }

    public function declineOffer(): void {
        Middleware::deliveryAuth();
        Middleware::verifyCsrf();
        $partnerId = (int) Session::get('delivery_partner_id');
        $orderId = (int) ($_POST['order_id'] ?? 0);
        
        require_once APP_PATH . '/services/DispatchService.php';
        require_once APP_PATH . '/models/DeliveryOffer.php';
        $dispatchService = new DispatchService();
        
        $dispatchService->decline($orderId, $partnerId);
        
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) == 'xmlhttprequest') {
            header('Content-Type: application/json');
            echo json_encode(['success' => true]);
            exit;
        }
        $this->redirect('/delivery/dashboard');
    }

    // ─── Order Management ────────────────────────────────────────────────────

    /**
     * View a specific assigned order
     * GET /delivery/order/{id}
     */
    public function viewOrder(string $id): void {
        Middleware::deliveryAuth();

        $orderId   = (int) $id;
        $partnerId = (int) Session::get('delivery_partner_id');

        $order = $this->orderModel->findWithDeliveryDetails($orderId);

        if (!$order || (int)$order['delivery_partner_id'] !== $partnerId) {
            Session::setFlash('danger', 'Order not found or not assigned to you.');
            $this->redirect('/delivery/dashboard');
            return;
        }

        // Redirect tiffin batch milk-run orders directly to the sequential waypoint manifest!
        if (!empty($order['order_number']) && str_starts_with($order['order_number'], 'RUN-')) {
            $runCode = substr($order['order_number'], 4);
            $db = Database::getInstance();
            $stmt = $db->prepare("SELECT id FROM delivery_runs WHERE run_code = ? LIMIT 1");
            $stmt->execute([$runCode]);
            $runId = $stmt->fetchColumn();
            if ($runId) {
                $this->redirect('/delivery/run/' . $runId);
                return;
            }
        }

        require_once APP_PATH . '/models/OrderItem.php';
        $orderItemModel = new OrderItem();
        $orderItems = $orderItemModel->findByOrderId($orderId);

        $this->render('delivery/order_detail', [
            'title'      => 'Delivery Order #' . $order['order_number'],
            'order'      => $order,
            'orderItems' => $orderItems,
        ]);
    }

    /**
     * Accept an assigned order
     * POST /delivery/order/{id}/accept
     */
    public function acceptOrder(string $id): void {
        Middleware::deliveryAuth();
        Middleware::verifyCsrf();

        $orderId   = (int) $id;
        $partnerId = (int) Session::get('delivery_partner_id');

        $order = $this->orderModel->find($orderId);
        if (!$order || (int)($order['delivery_partner_id'] ?? 0) !== $partnerId) {
            Session::setFlash('danger', 'Order not found or not assigned to you.');
            $this->redirect('/delivery/dashboard');
            return;
        }

        if ($order['delivery_status'] !== DELIVERY_STATUS_ASSIGNED) {
            Session::setFlash('danger', 'Invalid status transition. Order must be in "Assigned" status.');
            $this->redirect('/delivery/order/' . $orderId);
            return;
        }

        $this->orderModel->updateDeliveryStatus($orderId, DELIVERY_STATUS_ACCEPTED);
        $this->notifyOrderParties($order, [
            'chef'  => ['Rider Heading to Kitchen', 'Rider confirmed order #' . $order['order_number'] . ' and is on the way to your kitchen.'],
            'admin' => ['Rider Confirmed', 'Rider confirmed order #' . $order['order_number'] . ' and is heading to the kitchen.'],
        ]);
        Session::setFlash('success', 'Order #' . $order['order_number'] . ' accepted! Head to the kitchen for pickup.');
        $this->redirect('/delivery/order/' . $orderId);
    }

    /**
     * Mark order as picked up from kitchen
     * POST /delivery/order/{id}/pickup
     */
    public function pickupOrder(string $id): void {
        Middleware::deliveryAuth();
        Middleware::verifyCsrf();

        $orderId   = (int) $id;
        $partnerId = (int) Session::get('delivery_partner_id');

        $order = $this->orderModel->find($orderId);
        if (!$order || (int)($order['delivery_partner_id'] ?? 0) !== $partnerId) {
            Session::setFlash('danger', 'Order not found or not assigned to you.');
            $this->redirect('/delivery/dashboard');
            return;
        }

        if ($order['delivery_status'] !== DELIVERY_STATUS_ACCEPTED) {
            Session::setFlash('danger', 'You must accept the order before marking it as picked up.');
            $this->redirect('/delivery/order/' . $orderId);
            return;
        }

        $this->orderModel->updateDeliveryStatus($orderId, DELIVERY_STATUS_PICKED_UP);
        $this->notifyOrderParties($order, [
            'admin'    => ['Order Picked Up', 'Order #' . $order['order_number'] . ' picked up by rider.'],
        ]);
        Session::setFlash('success', 'Order picked up! Mark as "Out for Delivery" when you start.');
        $this->redirect('/delivery/order/' . $orderId);
    }

    /**
     * Mark order as out for delivery
     * POST /delivery/order/{id}/out-for-delivery
     */
    public function outForDelivery(string $id): void {
        Middleware::deliveryAuth();
        Middleware::verifyCsrf();

        $orderId   = (int) $id;
        $partnerId = (int) Session::get('delivery_partner_id');

        $order = $this->orderModel->find($orderId);
        if (!$order || (int)($order['delivery_partner_id'] ?? 0) !== $partnerId) {
            Session::setFlash('danger', 'Order not found or not assigned to you.');
            $this->redirect('/delivery/dashboard');
            return;
        }

        if ($order['delivery_status'] !== DELIVERY_STATUS_PICKED_UP) {
            Session::setFlash('danger', 'You must pick up the order before starting delivery.');
            $this->redirect('/delivery/order/' . $orderId);
            return;
        }

        $this->orderModel->updateDeliveryStatus($orderId, DELIVERY_STATUS_OUT_FOR_DELIVERY, ORDER_STATUS_OUT_FOR_DELIVERY);

        // If grouped tiffin milk-run order, update delivery_runs to in_progress
        if (!empty($order['order_number']) && str_starts_with($order['order_number'], 'RUN-')) {
            $runCode = substr($order['order_number'], 4);
            $db = Database::getInstance();
            $db->prepare("UPDATE delivery_runs SET status = 'in_progress', started_at = NOW() WHERE run_code = ?")->execute([$runCode]);
        }

        // Notify customer
        try {
            require_once APP_PATH . '/models/Notification.php';
            $notif = new Notification();
            $notif->createForUser(
                (int) $order['customer_id'],
                'customer',
                'Your order is on its way!',
                'Order #' . $order['order_number'] . ' is out for delivery. Get ready!',
                'order_update',
                '/order/track/' . $orderId
            );
        } catch (Throwable $e) {
            error_log('[Kravyo] Out-for-delivery notification failed for order ' . $orderId . ': ' . $e->getMessage());
        }

        $this->notifyOrderParties($order, [
            'admin' => ['Out for Delivery', 'Order #' . $order['order_number'] . ' is out for delivery.'],
        ]);

        Session::setFlash('success', 'Order is now out for delivery! Head to the customer.');
        $this->redirect('/delivery/order/' . $orderId);
    }

    /**
     * Complete delivery with OTP verification
     * POST /delivery/order/{id}/complete
     */
    public function completeDelivery(string $id): void {
        Middleware::deliveryAuth();
        Middleware::verifyCsrf();

        $orderId   = (int) $id;
        $partnerId = (int) Session::get('delivery_partner_id');

        $submittedOtp = trim($_POST['delivery_otp'] ?? '');
        $alreadyDelivered = false;
        $order = null;

        // ── Atomic Delivery Completion ──────────────────────────────────────────
        // Lock the row with SELECT FOR UPDATE inside a transaction to prevent
        // duplicate completion, double earnings increment, or double notifications
        // if the delivery rider double-taps "Verify & Complete".
        $result = Database::withTransaction(function() use (
            $orderId, $partnerId, $submittedOtp, &$order, &$alreadyDelivered
        ) {
            $db = Database::getInstance();
            $stmt = $db->prepare(
                "SELECT * FROM orders WHERE id = :id AND delivery_partner_id = :partner_id LIMIT 1 FOR UPDATE"
            );
            $stmt->execute(['id' => $orderId, 'partner_id' => $partnerId]);
            $lockedOrder = $stmt->fetch();

            if (!$lockedOrder) {
                return 'not_found';
            }

            // Idempotency: if already completed (e.g. from network retry or rapid tap), skip silently
            if ($lockedOrder['delivery_status'] === DELIVERY_STATUS_DELIVERED || $lockedOrder['order_status'] === ORDER_STATUS_DELIVERED) {
                $alreadyDelivered = true;
                $order = $lockedOrder;
                return 'already_delivered';
            }

            if ($lockedOrder['delivery_status'] !== DELIVERY_STATUS_OUT_FOR_DELIVERY) {
                return 'not_out_for_delivery';
            }

            $isTiffin = (($lockedOrder['order_type'] ?? 'standard') === 'tiffin');

            // Verify OTP against locked row (Bypassed for recurring daily tiffins)
            if (!$isTiffin) {
                if (empty($submittedOtp) || (string)$lockedOrder['delivery_otp'] !== (string)$submittedOtp) {
                    return 'invalid_otp';
                }
            }

            // Mark as delivered
            $this->orderModel->updateDeliveryStatus($orderId, DELIVERY_STATUS_DELIVERED, ORDER_STATUS_DELIVERED);

            // Update payment status for COD
            if ($lockedOrder['payment_method'] === PAYMENT_METHOD_COD) {
                $this->orderModel->updatePaymentStatus($orderId, PAYMENT_STATUS_COMPLETED);
            }

            // Update delivery partner stats exactly ONCE
            $this->partnerModel->incrementDeliveryStats($partnerId, (float)$lockedOrder['total_amount']);
            $this->partnerModel->setIsBusy($partnerId, 0);

            // Complete Tiffin Delivery if applicable
            if (($lockedOrder['order_type'] ?? 'standard') === 'tiffin') {
                require_once APP_PATH . '/models/SubscriptionDelivery.php';
                $sdModel = new SubscriptionDelivery();

                // If this is a grouped tiffin milk-run order (RUN-TR-...)
                if (!empty($lockedOrder['order_number']) && str_starts_with($lockedOrder['order_number'], 'RUN-')) {
                    $runCode = substr($lockedOrder['order_number'], 4);
                    $runStmt = $db->prepare("SELECT id FROM delivery_runs WHERE run_code = ? LIMIT 1");
                    $runStmt->execute([$runCode]);
                    $runRow = $runStmt->fetch();
                    if ($runRow) {
                        $rId = (int)$runRow['id'];
                        $db->prepare("UPDATE delivery_runs SET status = 'completed', completed_at = NOW() WHERE id = ?")->execute([$rId]);
                        $db->prepare("UPDATE delivery_run_stops SET status = 'completed', completed_at = NOW() WHERE run_id = ?")->execute([$rId]);
                        $db->prepare("UPDATE subscription_deliveries SET status = 'delivered' WHERE run_id = ?")->execute([$rId]);
                    }
                } elseif (!empty($lockedOrder['subscription_delivery_id'])) {
                    $sdModel->updateStatus((int)$lockedOrder['subscription_delivery_id'], 'delivered', (int)$lockedOrder['kitchen_id']);
                }
            }

            $order = $lockedOrder;
            return 'success';
        });

        if ($result === 'not_found') {
            Session::setFlash('danger', 'Order not found or not assigned to you.');
            $this->redirect('/delivery/dashboard');
            return;
        }

        if ($result === 'not_out_for_delivery') {
            Session::setFlash('danger', 'Order must be "Out for Delivery" before completing.');
            $this->redirect('/delivery/order/' . $orderId);
            return;
        }

        if ($result === 'invalid_otp') {
            Session::setFlash('danger', 'Invalid delivery OTP. Please ask the customer for the correct code.');
            $this->redirect('/delivery/order/' . $orderId);
            return;
        }

        if ($alreadyDelivered) {
            // Already delivered by concurrent request — don't re-credit earnings or duplicate notifications
            Session::setFlash('success', '✅ Order #' . $order['order_number'] . ' is already marked delivered!');
            $this->redirect('/delivery/dashboard');
            return;
        }

        // Notify customer (outside transaction — external calls must not hold locks)
        try {
            require_once APP_PATH . '/models/Notification.php';
            $notif = new Notification();
            $notif->createForUser(
                (int) $order['customer_id'],
                'customer',
                'Order Delivered! 🎉',
                'Your order #' . $order['order_number'] . ' has been delivered. Enjoy your meal!',
                'order_update',
                '/order/track/' . $orderId
            );
        } catch (Throwable $e) {
            error_log('[Kravyo] Delivered notification failed for order ' . $orderId . ': ' . $e->getMessage());
        }

        $this->notifyOrderParties($order, [
            'admin' => ['Order Delivered', 'Order #' . $order['order_number'] . ' delivered (' . format_currency((float) $order['total_amount']) . ').'],
        ]);

        Session::setFlash('success', '✅ Order #' . $order['order_number'] . ' delivered successfully!');
        $this->redirect('/delivery/dashboard');
    }

    /**
     * Record Doorstep UPI Payment collected by Delivery Partner (Test Mode)
     * POST /delivery/order/{id}/doorstep-upi
     */
    public function recordDoorstepUpiPayment(string $id): void {
        Middleware::deliveryAuth();
        Middleware::verifyCsrf();

        $orderId   = (int) $id;
        $partnerId = (int) Session::get('delivery_partner_id');

        $order = null;
        $updated = false;

        $result = Database::withTransaction(function() use ($orderId, $partnerId, &$order, &$updated) {
            $db = Database::getInstance();
            $stmt = $db->prepare(
                "SELECT * FROM orders WHERE id = :id AND delivery_partner_id = :partner_id LIMIT 1 FOR UPDATE"
            );
            $stmt->execute(['id' => $orderId, 'partner_id' => $partnerId]);
            $lockedOrder = $stmt->fetch();

            if (!$lockedOrder) {
                return 'not_found';
            }

            if ($lockedOrder['delivery_status'] !== DELIVERY_STATUS_OUT_FOR_DELIVERY) {
                return 'not_out_for_delivery';
            }

            // If already marked as paid
            if ($lockedOrder['payment_status'] === PAYMENT_STATUS_COMPLETED && $lockedOrder['payment_method'] === 'upi') {
                $order = $lockedOrder;
                return 'already_paid';
            }

            $utr = 'UPI-DOORSTEP-' . strtoupper(substr(md5((string)time() . (string)$orderId), 0, 8));

            $updateStmt = $db->prepare(
                "UPDATE orders 
                 SET payment_method = 'upi', 
                     payment_status = :status, 
                     razorpay_payment_id = :utr 
                 WHERE id = :id"
            );
            $updateStmt->execute([
                'status' => PAYMENT_STATUS_COMPLETED,
                'utr'    => $utr,
                'id'     => $orderId,
            ]);

            $order = $lockedOrder;
            $updated = true;
            return 'success';
        });

        if ($result === 'not_found') {
            Session::setFlash('danger', 'Order not found or not assigned to you.');
            $this->redirect('/delivery/dashboard');
            return;
        }

        if ($result === 'not_out_for_delivery') {
            Session::setFlash('danger', 'Order must be "Out for Delivery" to record doorstep payment.');
            $this->redirect('/delivery/order/' . $orderId);
            return;
        }

        if ($result === 'already_paid') {
            Session::setFlash('info', 'UPI payment for this order was already recorded! Ask the customer for the delivery OTP.');
            $this->redirect('/delivery/order/' . $orderId);
            return;
        }

        Session::setFlash('success', '✅ Doorstep UPI payment of ' . format_currency((float)$order['total_amount']) . ' recorded successfully! Now enter the 4-digit Delivery OTP to complete delivery.');
        $this->redirect('/delivery/order/' . $orderId);
    }

    /**
     * Record Doorstep Split Payment (Partial Cash + Partial UPI QR) in Test Mode
     * POST /delivery/order/{id}/doorstep-split
     */
    public function recordDoorstepSplitPayment(string $id): void {
        Middleware::deliveryAuth();
        Middleware::verifyCsrf();

        $orderId      = (int) $id;
        $partnerId    = (int) Session::get('delivery_partner_id');
        $cashAmount   = round((float) ($_POST['cash_amount'] ?? 0), 2);
        $onlineAmount = round((float) ($_POST['online_amount'] ?? 0), 2);

        if ($cashAmount <= 0 || $onlineAmount <= 0) {
            Session::setFlash('danger', 'Both cash and UPI amounts must be greater than zero for split payment.');
            $this->redirect('/delivery/order/' . $orderId);
            return;
        }

        $order = null;

        $result = Database::withTransaction(function() use ($orderId, $partnerId, $cashAmount, $onlineAmount, &$order) {
            $db = Database::getInstance();
            $stmt = $db->prepare(
                "SELECT * FROM orders WHERE id = :id AND delivery_partner_id = :partner_id LIMIT 1 FOR UPDATE"
            );
            $stmt->execute(['id' => $orderId, 'partner_id' => $partnerId]);
            $lockedOrder = $stmt->fetch();

            if (!$lockedOrder) {
                return 'not_found';
            }

            if ($lockedOrder['delivery_status'] !== DELIVERY_STATUS_OUT_FOR_DELIVERY) {
                return 'not_out_for_delivery';
            }

            // Verify totals match order amount exactly
            $totalExpected = round((float) $lockedOrder['total_amount'], 2);
            if (round($cashAmount + $onlineAmount, 2) !== $totalExpected) {
                $order = $lockedOrder;
                return 'mismatched_amount';
            }

            // If already marked as paid
            if ($lockedOrder['payment_status'] === PAYMENT_STATUS_COMPLETED) {
                $order = $lockedOrder;
                return 'already_paid';
            }

            $utr = 'UPI-SPLIT-' . strtoupper(substr(md5((string)time() . (string)$orderId), 0, 8));

            $updateStmt = $db->prepare(
                "UPDATE orders 
                 SET payment_method = 'split', 
                     payment_status = :status, 
                     paid_cash_amount = :cash,
                     paid_online_amount = :online,
                     razorpay_payment_id = :utr 
                 WHERE id = :id"
            );
            $updateStmt->execute([
                'status' => PAYMENT_STATUS_COMPLETED,
                'cash'   => $cashAmount,
                'online' => $onlineAmount,
                'utr'    => $utr,
                'id'     => $orderId,
            ]);

            $order = $lockedOrder;
            return 'success';
        });

        if ($result === 'not_found') {
            Session::setFlash('danger', 'Order not found or not assigned to you.');
            $this->redirect('/delivery/dashboard');
            return;
        }

        if ($result === 'not_out_for_delivery') {
            Session::setFlash('danger', 'Order must be "Out for Delivery" to record doorstep payment.');
            $this->redirect('/delivery/order/' . $orderId);
            return;
        }

        if ($result === 'mismatched_amount') {
            Session::setFlash('danger', 'The sum of Cash and UPI amounts must equal the order total (' . format_currency((float)$order['total_amount']) . ').');
            $this->redirect('/delivery/order/' . $orderId);
            return;
        }

        if ($result === 'already_paid') {
            Session::setFlash('info', 'Payment for this order was already recorded! Ask the customer for the delivery OTP.');
            $this->redirect('/delivery/order/' . $orderId);
            return;
        }

        Session::setFlash('success', '✅ Split payment recorded: Cash ' . format_currency($cashAmount) . ' + UPI ' . format_currency($onlineAmount) . ' (Total ' . format_currency((float)$order['total_amount']) . ') settled! Now enter the 4-digit Delivery OTP to complete delivery.');
        $this->redirect('/delivery/order/' . $orderId);
    }

    /**
     * Mark delivery as failed (customer unavailable)
     * POST /delivery/order/{id}/failed
     */
    public function failedDelivery(string $id): void {
        Middleware::deliveryAuth();
        Middleware::verifyCsrf();

        $orderId   = (int) $id;
        $partnerId = (int) Session::get('delivery_partner_id');

        $order = $this->orderModel->find($orderId);
        if (!$order || (int)($order['delivery_partner_id'] ?? 0) !== $partnerId) {
            Session::setFlash('danger', 'Order not found or not assigned to you.');
            $this->redirect('/delivery/dashboard');
            return;
        }

        $allowedStatuses = [DELIVERY_STATUS_ACCEPTED, DELIVERY_STATUS_PICKED_UP, DELIVERY_STATUS_OUT_FOR_DELIVERY];
        if (!in_array($order['delivery_status'], $allowedStatuses)) {
            Session::setFlash('danger', 'Cannot mark this order as failed from current status.');
            $this->redirect('/delivery/order/' . $orderId);
            return;
        }

        $reason = sanitize(trim($_POST['fail_reason'] ?? 'Customer unavailable'));

        $this->orderModel->updateDeliveryStatus($orderId, DELIVERY_STATUS_FAILED, ORDER_STATUS_DELIVERY_FAILED, $reason);
        $this->partnerModel->setIsBusy($partnerId, 0);

        // Notify customer
        try {
            require_once APP_PATH . '/models/Notification.php';
            $notif = new Notification();
            $notif->createForUser(
                (int) $order['customer_id'],
                'customer',
                'Delivery Issue',
                'We could not deliver your order #' . $order['order_number'] . '. Reason: ' . $reason . '. Our admin will resolve this.',
                'order_update',
                '/order/track/' . $orderId
            );
        } catch (Throwable $e) {
            error_log('[Kravyo] Delivery-failed notification failed for order ' . $orderId . ': ' . $e->getMessage());
        }

        $this->notifyOrderParties($order, [
            'chef'  => ['Delivery Failed', 'Delivery of order #' . $order['order_number'] . ' failed. Reason: ' . $reason],
            'admin' => ['Delivery Failed — Action Needed', 'Order #' . $order['order_number'] . ' could not be delivered. Reason: ' . $reason],
        ], 'system_alert');

        Session::setFlash('warning', 'Order #' . $order['order_number'] . ' marked as delivery failed. Admin has been notified.');
        $this->redirect('/delivery/dashboard');
    }

    /**
     * Send toast notifications to the parties of an order.
     * @param array $order    Order row (needs id, customer_id, kitchen_id)
     * @param array $messages ['customer'|'chef'|'admin' => [title, message]]
     */
    private function notifyOrderParties(array $order, array $messages, string $type = 'order_update'): void {
        try {
            require_once APP_PATH . '/models/Notification.php';
            $notif   = new Notification();
            $orderId = (int) $order['id'];

            if (isset($messages['customer']) && !empty($order['customer_id'])) {
                [$t, $m] = $messages['customer'];
                $notif->createForUser((int) $order['customer_id'], 'customer', $t, $m, $type, '/order/track/' . $orderId);
            }
            if (isset($messages['chef']) && !empty($order['kitchen_id'])) {
                [$t, $m] = $messages['chef'];
                $notif->notifyKitchenOwner((int) $order['kitchen_id'], $t, $m, $type, '/chef/orders');
            }
        } catch (Throwable $e) {
            error_log('[Kravyo] notifyOrderParties failed for order ' . ($order['id'] ?? '?') . ': ' . $e->getMessage());
        }
    }

    // ─── History ─────────────────────────────────────────────────────────────

    /**
     * Delivery history
     * GET /delivery/history
     */
    public function history(): void {
        Middleware::deliveryAuth();

        $partnerId = (int) Session::get('delivery_partner_id');
        $deliveries = $this->orderModel->findDeliveryHistory($partnerId);

        $this->render('delivery/history', [
            'title'      => 'Delivery History',
            'deliveries' => $deliveries,
        ]);
    }

    // ─── Multi-Tiffin Batch Delivery Runs (Phase 13) ───────────────────────────

    /**
     * Browse available tiffin batch runs & view active run
     * GET /delivery/runs
     */
    public function tiffinRuns(): void {
        Middleware::deliveryAuth();

        require_once APP_PATH . '/models/DeliveryRun.php';
        $runModel  = new DeliveryRun();
        $partnerId = (int) Session::get('delivery_partner_id');
        $partner   = $this->partnerModel->findWithUser($partnerId);
        $city      = $partner['city'] ?? 'Bardoli';

        $activeRun     = $runModel->getActiveRunForPartner($partnerId);
        $availableRuns = $runModel->getAvailableRunsForCity($city);

        $this->render('delivery/runs', [
            'title'         => 'Tiffin Batch Delivery Runs',
            'partner'       => $partner,
            'activeRun'     => $activeRun,
            'availableRuns' => $availableRuns,
            'city'          => $city
        ]);
    }

    /**
     * View detailed step-by-step waypoint manifest of a run
     * GET /delivery/run/{id}
     */
    public function tiffinRunDetail(string $id): void {
        Middleware::deliveryAuth();

        require_once APP_PATH . '/models/DeliveryRun.php';
        $runModel  = new DeliveryRun();
        $runId     = (int) $id;
        $partnerId = (int) Session::get('delivery_partner_id');
        $run       = $runModel->getRunDetails($runId);

        if (!$run) {
            Session::setFlash('danger', 'Tiffin delivery run not found.');
            $this->redirect('/delivery/runs');
            return;
        }

        $partner = $this->partnerModel->findWithUser($partnerId);

        $this->render('delivery/run_manifest', [
            'title'   => 'Run Manifest #' . $run['run_code'],
            'partner' => $partner,
            'run'     => $run,
            'stops'   => $run['stops'] ?? []
        ]);
    }

    /**
     * Accept a tiffin batch run
     * POST /delivery/run/{id}/accept
     */
    public function acceptTiffinRun(string $id): void {
        Middleware::deliveryAuth();
        Middleware::verifyCsrf();

        require_once APP_PATH . '/models/DeliveryRun.php';
        $runModel  = new DeliveryRun();
        $runId     = (int) $id;
        $partnerId = (int) Session::get('delivery_partner_id');

        // Check if partner already has an active run
        $existing = $runModel->getActiveRunForPartner($partnerId);
        if ($existing) {
            Session::setFlash('warning', 'You already have an active tiffin run in progress! Complete it first.');
            $this->redirect('/delivery/run/' . $existing['id']);
            return;
        }

        $success = $runModel->assignPartner($runId, $partnerId);
        if ($success) {
            Session::setFlash('success', 'Batch run accepted! Review your pickup and drop-off manifest.');
            $this->redirect('/delivery/run/' . $runId);
        } else {
            Session::setFlash('danger', 'Could not accept run. It may have already been claimed.');
            $this->redirect('/delivery/runs');
        }
    }

    /**
     * Start the delivery run
     * POST /delivery/run/{id}/start
     */
    public function startTiffinRun(string $id): void {
        Middleware::deliveryAuth();
        Middleware::verifyCsrf();

        require_once APP_PATH . '/models/DeliveryRun.php';
        $runModel  = new DeliveryRun();
        $runId     = (int) $id;
        $partnerId = (int) Session::get('delivery_partner_id');

        $success = $runModel->startRun($runId, $partnerId);
        if ($success) {
            Session::setFlash('success', 'Tiffin run started! Head to your first kitchen pickup.');
        } else {
            Session::setFlash('danger', 'Could not start run.');
        }
        $this->redirect('/delivery/run/' . $runId);
    }

    /**
     * Complete a single stop (kitchen pickup or customer delivery with OTP)
     * POST /delivery/run/{runId}/stop/{stopId}/complete
     */
    public function completeTiffinStop(string $runId, string $stopId): void {
        Middleware::deliveryAuth();
        Middleware::verifyCsrf();

        require_once APP_PATH . '/models/DeliveryRun.php';
        $runModel  = new DeliveryRun();
        $rId       = (int) $runId;
        $sId       = (int) $stopId;
        $partnerId = (int) Session::get('delivery_partner_id');

        $otp       = trim($_POST['delivery_otp'] ?? '');

        $result = $runModel->completeStop($rId, $sId, $otp);

        if ($result['success']) {
            if (!empty($result['run_completed'])) {
                Session::setFlash('success', '🎉 All tiffins delivered! Delivery run completed and payout credited to your wallet.');
                $this->redirect('/delivery/runs');
                return;
            } else {
                Session::setFlash('success', $result['message']);
            }
        } else {
            Session::setFlash('danger', $result['message']);
        }

        $this->redirect('/delivery/run/' . $rId);
    }
}
