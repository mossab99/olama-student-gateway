<?php

if (!defined('ABSPATH')) {
    exit;
}
require_once __DIR__ . '/class-service-settings.php';

class Olama_Student_Gateway_Shortcode {
    private $providers;
    private $access;

    public function __construct(Olama_Student_Gateway_Provider_Registry $providers) {
        $this->providers = $providers;
        $this->access = new Olama_Student_Gateway_Access_Context();
        add_action('wp_login_failed', array($this, 'redirect_failed_gateway_login'), 10, 2);
        add_filter('login_redirect', array($this, 'restore_gateway_login_destination'), PHP_INT_MAX, 3);
    }

    public function restore_gateway_login_destination($redirect, $requested_redirect, $user) {
        if (!$user instanceof WP_User) {
            return $redirect;
        }

        return $this->posted_login_destination() ?: $redirect;
    }

    public function redirect_failed_gateway_login($username, $error) {
        $redirect = $this->posted_login_destination();
        if (!$redirect) {
            return;
        }

        wp_safe_redirect(add_query_arg('og_login', 'failed', $redirect));
        exit;
    }

    private function posted_login_destination() {
        if (!isset($_POST['olama_gateway_destination'], $_POST['olama_gateway_login_nonce']) ||
            !is_string($_POST['olama_gateway_destination']) || !is_string($_POST['olama_gateway_login_nonce'])) {
            return '';
        }

        $destination = wp_unslash($_POST['olama_gateway_destination']);
        $nonce = wp_unslash($_POST['olama_gateway_login_nonce']);
        if (!wp_verify_nonce($nonce, 'olama_student_gateway_login:' . $destination)) {
            return '';
        }

        return wp_validate_redirect($destination, '');
    }

    public function render($atts = array()) {
        wp_enqueue_style('olama-student-gateway');
        wp_enqueue_script('olama-student-gateway');
        $late_styles = $this->late_style_markup();

        if (!is_user_logged_in()) {
            return $late_styles . $this->render_login();
        }
        if (!current_user_can('olama_student_gateway_access')) {
            return $late_styles . $this->notice(__('Your account does not have access to the Student Gateway.', 'olama-student-gateway'), 'error');
        }

        $context = $this->access->current();
        if (is_wp_error($context)) {
            return $late_styles . $this->notice($context->get_error_message(), 'error', true);
        }

        $ministry_notice = '';
        if (isset($_POST['olama_ministry_submit'])) {
            $nonce = isset($_POST['_olama_ministry_nonce']) ? sanitize_text_field(wp_unslash($_POST['_olama_ministry_nonce'])) : '';
            if (!wp_verify_nonce($nonce, 'olama_ministry_submit')) {
                $ministry_notice = __('تعذر التحقق من الطلب. أعد تحميل الصفحة.', 'olama-student-gateway');
            } elseif (!Olama_Student_Gateway_Service_Settings::visible('ministry') || !empty($context['is_temp_family']) || !function_exists('olama_core') ||
                !get_option('olama_ministry_family_enabled', false)) {
                $ministry_notice = __('خدمة استكمال البيانات الإحصائية غير متاحة لهذا الحساب حالياً.', 'olama-student-gateway');
            } else {
                $posted_uid = isset($_POST['ministry_student_uid']) ? sanitize_text_field(wp_unslash($_POST['ministry_student_uid'])) : '';
                $authorized = $this->access->select_student($context, $posted_uid);
                if (is_wp_error($authorized) || !$authorized) {
                    $ministry_notice = __('تعذر التحقق من الطالب.', 'olama-student-gateway');
                } else {
                    $key = isset($_POST['ministry_field_key']) ? sanitize_key(wp_unslash($_POST['ministry_field_key'])) : '';
                    $value = isset($_POST['ministry_value']) ? wp_unslash($_POST['ministry_value']) : '';
                    $draft = isset($_POST['ministry_save_draft']);
                    $saved = olama_core()->student_statistics()->submit($posted_uid, $context['study_year'], $key, $value, get_current_user_id(), $draft);
                    $ministry_notice = is_wp_error($saved) ? $saved->get_error_message() :
                        ($draft ? __('تم حفظ المسودة.', 'olama-student-gateway') : __('تم إرسال المعلومة للمراجعة.', 'olama-student-gateway'));
                }
            }
        }

        $exam_view = isset($_GET['exam_view']) ? sanitize_key(wp_unslash($_GET['exam_view'])) : '';
        $requested_student = isset($_GET['og_student']) && is_string($_GET['og_student']) ? sanitize_text_field(wp_unslash($_GET['og_student'])) : '';
        if (!$requested_student && in_array($exam_view, array('dashboard', 'take', 'results', 'demo'), true) && isset($_GET['student_uid']) && is_string($_GET['student_uid'])) {
            // Exam Engine back links carry student_uid. Revalidate it through
            // the gateway ownership check before using it as the selection.
            $requested_student = sanitize_text_field(wp_unslash($_GET['student_uid']));
        }
        $weekly_video = null;
        $learning_notice = '';
        $weekly_link = isset($_GET['og_plan']) || isset($_GET['og_video']);
        if ($weekly_link) {
            $plan_id = isset($_GET['og_plan']) && is_scalar($_GET['og_plan']) ? absint($_GET['og_plan']) : 0;
            $video_id = isset($_GET['og_video']) && is_string($_GET['og_video']) ? sanitize_key(wp_unslash($_GET['og_video'])) : '';
            $exam_id = 'take' === $exam_view && isset($_GET['exam_id']) && is_scalar($_GET['exam_id']) ? absint($_GET['exam_id']) : 0;
            $target = $this->weekly_learning_target($context, $plan_id, $video_id, $exam_id);
            $matches = $target['students'] ?? array();
            if ($matches && $requested_student) {
                $matches = array_values(array_filter($matches, static function ($candidate) use ($requested_student) {
                    return $candidate['student_uid'] === $requested_student;
                }));
            }

            if (!$matches) {
                $learning_notice = __('المادة التعليمية غير متاحة لصفوف الطلاب المسجلين في هذا الحساب.', 'olama-student-gateway');
                $requested_student = '';
                $exam_view = '';
            } elseif ($exam_id && count($matches) > 1) {
                $links = '<div class="olama-gateway__panel" dir="rtl"><p>' . esc_html__('اختر الطالب للتقدم للامتحان:', 'olama-student-gateway') . '</p>';
                foreach ($matches as $candidate) {
                    $url = add_query_arg('og_student', $candidate['student_uid'], Olama_School_Plan::exam_gateway_url($exam_id, $plan_id));
                    $links .= '<p><a href="' . esc_url($url) . '">' . esc_html($candidate['student_name'] ?? $candidate['student_uid']) . '</a></p>';
                }
                return $late_styles . $links . '</div>';
            } else {
                $requested_student = $matches[0]['student_uid'];
                $weekly_video = $target['video'] ?? null;
                if ($exam_id) {
                    $_GET['student_uid'] = $requested_student;
                }
            }
        }

        // Shared weekly-plan links contain no student identity. Resolve only
        // members of this family whose current academic scope matches the exam.
        if (!$weekly_link && !$requested_student && 'take' === $exam_view && !empty($_GET['exam_id']) && class_exists('Olama_Exam_Manager')) {
            $target = Olama_Exam_Manager::get_exam(absint($_GET['exam_id']));
            $matches = array();
            if ($target && 'direct' === ($target->exam_type ?? '') && in_array($target->status, array('active', 'published'), true)) {
                foreach ($context['students'] as $candidate) {
                    $candidate_context = $context;
                    $candidate_context['student'] = $candidate;
                    $scope = (new Olama_Student_Gateway_School_Context_Provider())->resolve_scope($candidate_context);
                    if (!is_wp_error($scope) && (int) $scope['section_id'] === (int) $target->section_id &&
                        (int) $scope['academic_year_id'] === (int) $target->academic_year_id && (int) $scope['semester_id'] === (int) $target->semester_id) {
                        $matches[] = $candidate;
                    }
                }
            }
            if (count($matches) === 1) {
                $requested_student = $matches[0]['student_uid'];
                $_GET['student_uid'] = $requested_student;
            } else {
                $links = '<div class="olama-gateway__panel" dir="rtl"><p>' . esc_html($matches ? 'اختر الطالب للتقدم للامتحان:' : 'هذا الامتحان غير متاح لطلاب هذا الحساب.') . '</p>';
                foreach ($matches as $candidate) {
                    $url = add_query_arg(array('og_view' => 'exams', 'og_exam_section' => 'direct', 'exam_view' => 'take', 'exam_id' => absint($_GET['exam_id']), 'og_student' => $candidate['student_uid'], 'student_uid' => $candidate['student_uid']), get_permalink());
                    $links .= '<p><a href="' . esc_url($url) . '">' . esc_html($candidate['student_name'] ?? $candidate['student_uid']) . '</a></p>';
                }
                return $late_styles . $links . '</div>';
            }
        }
        $student = $this->access->select_student($context, $requested_student);
        if (is_wp_error($student)) {
            return $late_styles . $this->notice($student->get_error_message(), 'error');
        }
        if ($student) {
            $context['student'] = $student;
        } elseif (!empty($context['is_temp_family']) && !empty($context['students'])) {
            $student = reset($context['students']);
            $context['student'] = $student;
        }

        $views = $this->allowed_views((bool) $student, !empty($context['is_temp_family']));
        if (empty($context['study_year'])) unset($views['ministry']);
        $requested_view = isset($_GET['og_view']) ? sanitize_key(wp_unslash($_GET['og_view'])) : '';
        if ($weekly_link) {
            $requested_view = $learning_notice ? '' : ($weekly_video ? 'video_library' : 'exams');
        }
        $message_mode = isset($_GET['og_message']) ? sanitize_key(wp_unslash($_GET['og_message'])) : 'inbox';
        $message_modes = array_values(array_filter(array('inbox', 'compose'), static function ($mode) {
            return Olama_Student_Gateway_Service_Settings::visible('messages.' . $mode);
        }));
        if (!in_array($message_mode, $message_modes, true)) $message_mode = $message_modes ? $message_modes[0] : '';
        $exam_section = isset($_GET['og_exam_section']) ? sanitize_key(wp_unslash($_GET['og_exam_section'])) : '';
        $exam_sections = Olama_Student_Gateway_Service_Settings::exam_sections(!empty($context['is_temp_family']));
        if (!in_array($exam_section, $exam_sections, true)) $exam_section = $exam_sections ? $exam_sections[0] : '';
        if (!$requested_view && $exam_view && isset($views['exams'])) {
            $requested_view = 'exams';
        }
        $explicit_hidden_subview = ('exams' === $requested_view && isset($_GET['og_exam_section']) &&
            !Olama_Student_Gateway_Service_Settings::visible('exams.' . sanitize_key(wp_unslash($_GET['og_exam_section'])))) ||
            ('messages' === $requested_view && isset($_GET['og_message']) &&
            !Olama_Student_Gateway_Service_Settings::visible('messages.' . sanitize_key(wp_unslash($_GET['og_message']))));
        $default_view = $student && isset($views['dashboard']) ? 'dashboard' : (isset($views['family']) ? 'family' : key($views));
        $active_view = !$explicit_hidden_subview && $requested_view && isset($views[$requested_view]) ? $requested_view : ($default_view ?: 'unavailable');
        $base_url = get_permalink();
        if (!$base_url) {
            $base_url = home_url('/');
        }

        $view_data = $weekly_video && 'video_library' === $active_view ? array() : $this->load_view_data($active_view, $context, $message_mode);
        $allow_exam_embed = false;
        if (!$explicit_hidden_subview && 'exams' === $active_view && in_array($exam_view, array('take', 'results', 'demo'), true)) {
            if ('results' === $exam_view) {
                $attempt_id = isset($_GET['attempt_id']) ? absint($_GET['attempt_id']) : 0;
                foreach ((array) (isset($view_data['online_results']) ? $view_data['online_results'] : array()) as $result) {
                    $listed_attempt = is_object($result) ? ($result->attempt_id ?? 0) : ($result['attempt_id'] ?? 0);
                    if ($attempt_id && $attempt_id === absint($listed_attempt)) {
                        $allow_exam_embed = Olama_Student_Gateway_Service_Settings::visible('exams.online-results');
                        break;
                    }
                }
            } else {
                $exam_id = isset($_GET['exam_id']) ? absint($_GET['exam_id']) : 0;
                if ($exam_id && is_array($view_data) && !empty($view_data['online_exams'])) {
                    foreach ((array) $view_data['online_exams'] as $listed_exam) {
                        $listed_id = is_array($listed_exam) ? (isset($listed_exam['id']) ? $listed_exam['id'] : 0) : (isset($listed_exam->id) ? $listed_exam->id : 0);
                        $listed_type = is_array($listed_exam) ? (isset($listed_exam['exam_type']) ? $listed_exam['exam_type'] : 'exam') : (isset($listed_exam->exam_type) ? $listed_exam->exam_type : 'exam');
                        if ($exam_id === absint($listed_id)) {
                            $allow_exam_embed = Olama_Student_Gateway_Service_Settings::visible('exams.' . ('direct' === $listed_type ? 'direct' : ('quiz' === $listed_type ? 'short' : 'online')));
                            break;
                        }
                    }
                }
            }
        }

        $model = array(
            'base_url' => $base_url,
            'context' => $context,
            'student' => $student,
            'views' => $views,
            'active_view' => $active_view,
            'student_views' => $this->allowed_views(true, !empty($context['is_temp_family'])),
            'message_mode' => $message_mode,
            'exam_section' => $exam_section,
            'allow_exam_embed' => $allow_exam_embed,
            'data' => $view_data,
            'logout_url' => wp_logout_url($base_url),
            'ministry_notice' => $ministry_notice,
            'learning_notice' => $learning_notice,
            'weekly_video' => 'video_library' === $active_view ? $weekly_video : null,
        );

        ob_start();
        include OLAMA_STUDENT_GATEWAY_PATH . 'templates/gateway.php';
        return $late_styles . ob_get_clean();
    }

    /**
     * Members and other content guards may evaluate the gateway shortcode after
     * wp_head has already printed. In that case a normal enqueue is too late,
     * so print only the gateway styles (and Dashicons dependency) beside the
     * shortcode output instead of leaving the portal unstyled.
     */
    private function late_style_markup() {
        if (!did_action('wp_head')) {
            return '';
        }

        $exam_view = isset($_GET['exam_view']) ? sanitize_key(wp_unslash($_GET['exam_view'])) : '';
        $gateway_view = isset($_GET['og_view']) ? sanitize_key(wp_unslash($_GET['og_view'])) : '';
        $is_embedded_exam = 'exams' === $gateway_view && in_array($exam_view, array('take', 'results'), true);

        if ($is_embedded_exam) {
            // Some optimization/access stacks mark the registered gateway
            // handle as done even though its link tag was omitted. The Exam
            // Engine already uses a direct late link successfully, so mirror
            // that behavior for the shell on embedded exam routes.
            $markup = '<link rel="stylesheet" id="olama-student-gateway-embedded" href="'
                . esc_url(OLAMA_STUDENT_GATEWAY_URL . 'assets/css/gateway.css?ver=' . OLAMA_STUDENT_GATEWAY_VERSION)
                . '" type="text/css" media="all" />';

            if (!wp_style_is('dashicons', 'done')) {
                $markup .= '<link rel="stylesheet" id="dashicons-gateway-embedded" href="'
                    . esc_url(includes_url('css/dashicons.min.css'))
                    . '" type="text/css" media="all" />';
            }
            return $markup;
        }

        if (wp_style_is('olama-student-gateway', 'done')) {
            return '';
        }

        ob_start();
        wp_print_styles(array('dashicons', 'olama-student-gateway'));
        return (string) ob_get_clean();
    }

    private function allowed_views($has_student, $is_temp_family = false) {
        $views = $is_temp_family || !Olama_Student_Gateway_Service_Settings::visible('family') ? array() : array(
            'family' => array('label' => __('لوحة العائلة', 'olama-student-gateway'), 'icon' => 'dashicons-groups'),
        );
        if ($has_student) {
            if (Olama_Student_Gateway_Service_Settings::visible('dashboard'))
                $views['dashboard'] = array('label' => __('لوحة المتابعة', 'olama-student-gateway'), 'icon' => 'dashicons-dashboard');
            if (!$is_temp_family && function_exists('olama_core') &&
                get_option('olama_ministry_family_enabled', false) && Olama_Student_Gateway_Service_Settings::visible('ministry')) {
                $views['ministry'] = array('label' => __('البيانات الإحصائية', 'olama-student-gateway'), 'icon' => 'dashicons-id-alt');
            }
            $map = array(
                'weekly_plan' => array('olama_student_gateway_weekly_plan_view', __('الخطة الأسبوعية', 'olama-student-gateway'), 'dashicons-calendar-alt'),
                'schedule' => array('olama_student_gateway_schedule_view', __('الجدول الدراسي', 'olama-student-gateway'), 'dashicons-schedule'),
                'teachers' => array('olama_student_gateway_teachers_view', __('الساعات المكتبية', 'olama-student-gateway'), 'dashicons-welcome-learn-more'),
                'video_library' => array('olama_student_gateway_video_library_view', __('مكتبة الفيديو', 'olama-student-gateway'), 'dashicons-video-alt3'),
                'exams' => array('olama_student_gateway_exams_view', $is_temp_family ? __('الامتحانات الإلكترونية', 'olama-student-gateway') : __('الامتحانات والنتائج', 'olama-student-gateway'), 'dashicons-clipboard'),
                'evaluations' => array('olama_student_gateway_evaluations_view', __('التقييمات', 'olama-student-gateway'), 'dashicons-star-filled'),
                'attendance' => array('olama_student_gateway_attendance_view', __('الحضور والغياب', 'olama-student-gateway'), 'dashicons-yes-alt'),
                'transportation' => array('olama_student_gateway_transportation_view', __('المواصلات', 'olama-student-gateway'), 'dashicons-location-alt'),
                'stores' => array('olama_student_gateway_stores_view', __('الزي والكتب', 'olama-student-gateway'), 'dashicons-archive'),
                'messages' => array('olama_student_gateway_messages_view', __('صندوق البريد', 'olama-student-gateway'), 'dashicons-email-alt'),
            );
            foreach ($map as $key => $definition) {
                $visible = 'exams' === $key ? (bool) Olama_Student_Gateway_Service_Settings::exam_sections($is_temp_family) :
                    ('messages' === $key ? (Olama_Student_Gateway_Service_Settings::visible('messages.inbox') || Olama_Student_Gateway_Service_Settings::visible('messages.compose')) :
                    Olama_Student_Gateway_Service_Settings::visible($key));
                if ($visible && current_user_can($definition[0])) {
                    $views[$key] = array('label' => $definition[1], 'icon' => $definition[2]);
                }
            }
        }
        return $views;
    }

    private function load_view_data($view, array $context, $message_mode = 'inbox') {
        if ('unavailable' === $view) {
            return array();
        }
        if ('ministry' === $view && !empty($context['student']) && function_exists('olama_core')) {
            return olama_core()->student_statistics()->evaluate($context['student']['student_uid'], $context['study_year']);
        }
        if ('family' === $view) {
            $data = array();
            if (current_user_can('olama_student_gateway_finance_view') && Olama_Student_Gateway_Service_Settings::visible('family')) {
                $data['finance'] = $this->providers->data('core', $context, array('resource' => 'finance'));
            }
            if (
                current_user_can('olama_student_gateway_transportation_view')
                && Olama_Student_Gateway_Service_Settings::visible('transportation')
                && $this->providers->available('transportation')
                && !empty($context['students'])
            ) {
                // Transportation is a shared family arrangement. The first
                // student is the display record for the transportation card.
                $first_student = reset($context['students']);
                $student_context = $context;
                $student_context['student'] = $first_student;
                $data['transportation'] = $this->providers->data('transportation', $student_context);
                $data['transportation_student'] = $first_student;
            }
            return $data;
        }
        if ('dashboard' === $view) {
            $data = array();

            if (
                current_user_can('olama_student_gateway_weekly_plan_view')
                && Olama_Student_Gateway_Service_Settings::visible('weekly_plan')
                && $this->providers->available('weekly_plan')
            ) {
                $data['weekly_plan'] = $this->providers->data('weekly_plan', $context, array('week' => ''));
            }

            if (
                current_user_can('olama_student_gateway_exams_view')
                && Olama_Student_Gateway_Service_Settings::visible('exams.schedule')
                && $this->providers->available('exams')
            ) {
                $data['exams'] = $this->providers->data('exams', $context);
            }

            return $data;
        }
        if ('weekly_plan' === $view) {
            $week = isset($_GET['og_week']) ? wp_unslash($_GET['og_week']) : '';
            return $this->providers->data('weekly_plan', $context, array('week' => $week));
        }
        if ('schedule' === $view || 'teachers' === $view) {
            return $this->providers->data('school_context', $context, array('resource' => $view));
        }
        if ('video_library' === $view) {
            return $this->providers->data('video_library', $context);
        }
        if ('stores' === $view) {
            return $this->providers->data('stores', $context);
        }
        if ('transportation' === $view) {
            return $this->providers->data('transportation', $context);
        }
        if ('messages' === $view) {
            return $this->providers->data('messages', $context, array('mode' => $message_mode));
        }
        return $this->providers->data($view, $context);
    }

    private function weekly_learning_target(array $context, $plan_id, $video_id, $exam_id) {
        if (!$plan_id || (!$video_id && !$exam_id) || ($video_id && $exam_id) ||
            !empty($context['is_temp_family']) || !is_callable(array('Olama_School_Plan', 'get_published_plan'))) {
            return array();
        }

        $views = $this->allowed_views(true);
        if ($video_id ? !isset($views['video_library']) :
            (!isset($views['exams']) || !Olama_Student_Gateway_Service_Settings::visible('exams.direct'))) {
            return array();
        }

        $plan = Olama_School_Plan::get_published_plan($plan_id);
        $section = $plan ? Olama_School_Section::get_section($plan->section_id) : null;
        if (!$section || empty($section->grade_id)) {
            return array();
        }

        $matches = array();
        $provider = new Olama_Student_Gateway_School_Context_Provider();
        foreach ($context['students'] as $candidate) {
            $candidate_context = $context;
            $candidate_context['student'] = $candidate;
            $scope = $provider->resolve_scope($candidate_context);
            if (is_wp_error($scope) || (int) $scope['academic_year_id'] !== (int) $plan->academic_year_id ||
                (int) $scope['semester_id'] !== (int) $plan->semester_id ||
                (int) $scope['grade_id'] !== (int) $section->grade_id ||
                ($exam_id && (int) $scope['section_id'] !== (int) $plan->section_id)) {
                continue;
            }
            $student = $this->access->select_student($context, $candidate['student_uid']);
            if ($student && !is_wp_error($student)) {
                $matches[] = $student;
            }
        }
        if (!$matches) {
            return array();
        }

        if ($exam_id) {
            foreach (Olama_School_Plan::get_report_exams($plan) as $exam) {
                if ((int) $exam->id === $exam_id) {
                    return array('students' => $matches);
                }
            }
        } else {
            $videos = Olama_School_Plan::get_lesson_videos(
                $plan->section_id, $plan->subject_id, $plan->lesson_id, $plan->academic_year_id, $plan->semester_id
            );
            foreach (is_array($videos) ? $videos : array() as $video) {
                if ($video_id === ($video['id'] ?? '')) {
                    return array('students' => $matches, 'video' => array(
                        'url' => $video['url'],
                        'title' => $plan->lesson_title,
                        'part' => $video['part'] ?? 0,
                    ));
                }
            }
        }
        return array();
    }

    public function login_return_url() {
        $args = array();
        foreach (array('og_view', 'og_exam_section', 'exam_view', 'exam_id', 'og_student', 'student_uid', 'og_plan', 'og_video') as $key) {
            if (isset($_GET[$key]) && is_scalar($_GET[$key])) {
                $args[$key] = rawurlencode(sanitize_text_field(wp_unslash($_GET[$key])));
            }
        }
        return add_query_arg($args, get_permalink() ?: home_url('/'));
    }

    private function render_login() {
        ob_start();
        ?>
        <div class="olama-gateway-login" dir="rtl">
            <div class="olama-gateway-login__intro">
                <span class="olama-gateway-login__intro-tag"><?php esc_html_e('رحلة تعلم متكاملة', 'olama-student-gateway'); ?></span>
                <h2><?php esc_html_e('كل خطوة دراسية أقرب إليك', 'olama-student-gateway'); ?></h2>
                <p><?php esc_html_e('منصة واحدة تجمع متابعة الأبناء وخدماتهم التعليمية، لتبقى الأسرة شريكاً في كل إنجاز.', 'olama-student-gateway'); ?></p>
                <ul class="olama-gateway-login__benefits">
                    <li><span class="dashicons dashicons-calendar-alt" aria-hidden="true"></span><span><strong><?php esc_html_e('خطط وجداول دراسية', 'olama-student-gateway'); ?></strong><small><?php esc_html_e('نظرة واضحة على أسبوع الطالب الدراسي', 'olama-student-gateway'); ?></small></span></li>
                    <li><span class="dashicons dashicons-video-alt3" aria-hidden="true"></span><span><strong><?php esc_html_e('دروس وامتحانات مباشرة', 'olama-student-gateway'); ?></strong><small><?php esc_html_e('تعلّم وتدرّب وتابع التقدم', 'olama-student-gateway'); ?></small></span></li>
                    <li><span class="dashicons dashicons-chart-bar" aria-hidden="true"></span><span><strong><?php esc_html_e('متابعة الأداء والنتائج', 'olama-student-gateway'); ?></strong><small><?php esc_html_e('الحضور والتقييمات ومواعيد الامتحانات', 'olama-student-gateway'); ?></small></span></li>
                    <li><span class="dashicons dashicons-email-alt" aria-hidden="true"></span><span><strong><?php esc_html_e('خدمات الأسرة والتواصل', 'olama-student-gateway'); ?></strong><small><?php esc_html_e('المواصلات والكتب والرسائل المدرسية', 'olama-student-gateway'); ?></small></span></li>
                </ul>
                <div class="olama-gateway-login__intro-footer"><?php esc_html_e('بيئة تعليمية مترابطة بين الطالب والأسرة والمدرسة', 'olama-student-gateway'); ?></div>
            </div>
            <div class="olama-gateway-login__form">
                <div class="olama-gateway-login__form-head">
                    <span class="olama-gateway-login__welcome"><?php esc_html_e('مرحباً بعودتكم', 'olama-student-gateway'); ?></span>
                    <h2><?php esc_html_e('تسجيل الدخول', 'olama-student-gateway'); ?></h2>
                    <p><?php esc_html_e('بوابة العائلة', 'olama-student-gateway'); ?></p>
                </div>
                <?php
                if (isset($_GET['og_login']) && 'failed' === sanitize_key(wp_unslash($_GET['og_login']))) {
                    echo '<div class="olama-gateway-notice olama-gateway-notice--error olama-gateway-login__error" role="alert">'
                        . esc_html__('تعذّر تسجيل الدخول. تحقّق من بيانات الدخول وحاول مرة أخرى.', 'olama-student-gateway')
                        . '</div>';
                }

                $destination = $this->login_return_url();
                // WordPress inserts extra fields through this filter, not a wp_login_form argument.
                $login_fields = static function ($html) use ($destination) {
                    return $html . sprintf(
                        '<input type="hidden" name="olama_gateway_destination" value="%s"><input type="hidden" name="olama_gateway_login_nonce" value="%s">',
                        esc_attr($destination),
                        esc_attr(wp_create_nonce('olama_student_gateway_login:' . $destination))
                    );
                };
                add_filter('login_form_middle', $login_fields);
                wp_login_form(array(
                    'redirect' => $destination,
                    'label_username' => __('رقم العائلة', 'olama-student-gateway'),
                    'label_password' => __('كلمة المرور', 'olama-student-gateway'),
                    'label_remember' => __('تذكّرني', 'olama-student-gateway'),
                    'label_log_in' => __('تسجيل الدخول', 'olama-student-gateway'),
                    'remember' => true,
                ));
                remove_filter('login_form_middle', $login_fields);
                ?>
                <p class="olama-gateway-login__security"><?php esc_html_e('أدخل رقم العائلة وكلمة المرور.', 'olama-student-gateway'); ?></p>
            </div>
        </div>
        <?php
        return ob_get_clean();
    }

    private function notice($message, $type = 'info', $logout = false) {
        $output = '<div class="olama-gateway-notice olama-gateway-notice--' . esc_attr($type) . '" dir="rtl">' . esc_html($message);
        if ($logout) {
            $output .= ' <a href="' . esc_url(wp_logout_url(get_permalink() ? get_permalink() : home_url('/'))) . '">' . esc_html__('Sign out', 'olama-student-gateway') . '</a>';
        }
        return $output . '</div>';
    }
}
