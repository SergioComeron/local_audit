<?php
/**
 * Funciones internas del plugin local_audit.
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Devuelve las entregas de tipo assign filtradas por usuario y/o curso.
 * Incluye tanto usuarios activos como suspendidos; excluye eliminados.
 *
 * @param int $userid   0 = sin filtro por usuario.
 * @param int $courseid 0 = sin filtro por curso.
 * @return array Filas de resultado (stdClass).
 */
function local_audit_get_submissions(int $userid, int $courseid): array {
    global $DB;

    $conditions = ['s.latest = 1', 'u.deleted = 0'];
    $params     = [];

    if ($userid > 0) {
        $conditions[] = 's.userid = :userid';
        $params['userid'] = $userid;
    }
    if ($courseid > 0) {
        $conditions[] = 'a.course = :courseid';
        $params['courseid'] = $courseid;
    }

    $where = implode(' AND ', $conditions);

    $sql = "SELECT s.id          AS subid,
                   s.userid,
                   s.assignment  AS assignid,
                   s.status,
                   s.timecreated,
                   s.timemodified,
                   s.attemptnumber,
                   u.firstname,
                   u.lastname,
                   u.firstnamephonetic,
                   u.lastnamephonetic,
                   u.middlename,
                   u.alternatename,
                   u.username,
                   u.email,
                   u.suspended,
                   a.name        AS assignname,
                   a.course      AS courseid,
                   c.fullname    AS coursename,
                   c.shortname   AS courseshortname,
                   cm.id         AS cmid
              FROM {assign_submission} s
              JOIN {user}             u  ON  u.id       = s.userid
              JOIN {assign}           a  ON  a.id       = s.assignment
              JOIN {course}           c  ON  c.id       = a.course
              JOIN {course_modules}   cm ON  cm.course  = a.course
                                         AND cm.instance = a.id
                                         AND cm.module   = (SELECT id FROM {modules} WHERE name = 'assign')
                                         AND cm.visible = 1
                                         AND cm.deletioninprogress = 0
             WHERE {$where}
          ORDER BY c.fullname, a.name, u.lastname, u.firstname";

    return $DB->get_records_sql($sql, $params);
}

/**
 * Devuelve los ficheros de corrección subidos por el profesor para un usuario
 * en un assign concreto.
 *
 * Recorre TODAS las calificaciones (assign_grades) del usuario en ese assign,
 * no solo la del intento actual, para no perder correcciones cuando hay
 * intentos reabiertos y el profesor calificó en un attemptnumber distinto al
 * de la entrega marcada como `latest`. Incluye dos orígenes:
 *   - assignfeedback_file / feedback_files  → ficheros subidos manualmente.
 *   - assignfeedback_editpdf / download     → PDF anotado generado por EditPDF.
 * En ambos casos el itemid del fichero es el id del registro de calificación.
 *
 * @param int $contextid Context id del módulo (context_module).
 * @param int $assignid  Id del assign (mdl_assign.id).
 * @param int $userid    Id del usuario.
 * @return stored_file[] Ficheros (sin directorios), indexados por id de fichero.
 */
function local_audit_get_feedback_files(int $contextid, int $assignid, int $userid): array {
    global $DB;

    $gradeids = $DB->get_fieldset_select('assign_grades', 'id',
        'assignment = :assignid AND userid = :userid',
        ['assignid' => $assignid, 'userid' => $userid]);
    if (empty($gradeids)) {
        return [];
    }

    $fs    = get_file_storage();
    $areas = [
        'assignfeedback_file'    => 'feedback_files',
        'assignfeedback_editpdf' => 'download',
    ];

    $result = [];
    foreach ($gradeids as $gradeid) {
        foreach ($areas as $component => $filearea) {
            foreach ($fs->get_area_files($contextid, $component, $filearea, $gradeid, 'filename', false) as $f) {
                $result[$f->get_id()] = $f;
            }
        }
    }
    return $result;
}

/**
 * Devuelve una etiqueta HTML con el estado de una entrega.
 *
 * @param string|null $status Valor del campo mdl_assign_submission.status.
 * @return string HTML.
 */
function local_audit_status_label(?string $status): string {
    switch ($status) {
        case 'submitted':
            return html_writer::tag('span',
                get_string('statussubmitted', 'local_audit'),
                ['class' => 'badge badge-success bg-success text-white']);
        case 'draft':
            return html_writer::tag('span',
                get_string('statusdraft', 'local_audit'),
                ['class' => 'badge badge-warning bg-warning text-dark']);
        case 'reopened':
            return html_writer::tag('span',
                get_string('statusreopened', 'local_audit'),
                ['class' => 'badge badge-info bg-info text-white']);
        default:
            return html_writer::tag('span',
                get_string('statusnew', 'local_audit'),
                ['class' => 'badge badge-secondary bg-secondary text-white']);
    }
}

/**
 * Devuelve la etiqueta de texto plano (para CSV) del estado de una entrega.
 *
 * @param string|null $status
 * @return string
 */
function local_audit_status_text(?string $status): string {
    switch ($status) {
        case 'submitted': return get_string('statussubmitted', 'local_audit');
        case 'draft':     return get_string('statusdraft',     'local_audit');
        case 'reopened':  return get_string('statusreopened',  'local_audit');
        default:          return get_string('statusnew',       'local_audit');
    }
}

// ── Tiempo (block_dedication) ─────────────────────────────────────────────

/**
 * Comprueba si el plugin block_dedication está instalado y disponible.
 *
 * @return bool
 */
function local_audit_dedication_available(): bool {
    return class_exists('\\block_dedication\\lib\\utils');
}

/**
 * Devuelve el tiempo estimado de un usuario por curso usando block_dedication.
 *
 * Si $courseid > 0 devuelve un único elemento con el detalle de sesiones.
 * Si $courseid = 0 devuelve todos los cursos en los que el usuario está matriculado.
 *
 * @param int $userid   Obligatorio (> 0).
 * @param int $courseid 0 = todos los cursos matriculados.
 * @return array        Objetos con: courseid, coursename, shortname, timesecs,
 *                      timeformatted, sessions (array de sesiones).
 */
function local_audit_get_dedication(int $userid, int $courseid, int $mintime = 0, int $maxtime = 0): array {
    global $DB;

    if (!local_audit_dedication_available()) {
        return [];
    }

    if ($courseid > 0) {
        $courses = $DB->get_records_sql(
            "SELECT DISTINCT c.id, c.fullname, c.shortname, c.startdate
               FROM {course} c
               JOIN {enrol} e            ON e.courseid = c.id
               JOIN {user_enrolments} ue ON ue.enrolid = e.id
              WHERE ue.userid = :userid AND c.id = :courseid",
            ['userid' => $userid, 'courseid' => $courseid]
        );
    } else {
        $courses = $DB->get_records_sql(
            "SELECT DISTINCT c.id, c.fullname, c.shortname, c.startdate
               FROM {course} c
               JOIN {enrol} e            ON e.courseid = c.id
               JOIN {user_enrolments} ue ON ue.enrolid = e.id
              WHERE ue.userid = :userid AND c.id <> 1
           ORDER BY c.fullname",
            ['userid' => $userid]
        );
    }

    $user    = $DB->get_record('user', ['id' => $userid]);
    $results = [];

    foreach ($courses as $course) {
        $manager  = new \block_dedication\lib\manager($course, $mintime ?: null, $maxtime ?: null);
        $sessions = $manager->get_user_dedication($user, false);

        $total = 0;
        foreach ($sessions as $s) {
            $total += $s->dedicationtime;
        }

        $results[] = (object)[
            'courseid'      => $course->id,
            'coursename'    => $course->fullname,
            'shortname'     => $course->shortname,
            'timesecs'      => $total,
            'timeformatted' => \block_dedication\lib\utils::format_dedication($total),
            'sessions'      => $sessions,
        ];
    }

    // Ordenar por tiempo descendente.
    usort($results, function ($a, $b) { return $b->timesecs - $a->timesecs; });

    return $results;
}

// ── Quiz ──────────────────────────────────────────────────────────────────

/**
 * Devuelve los intentos de quiz filtrados por usuario y/o curso.
 * Incluye usuarios suspendidos; excluye eliminados.
 *
 * @param int $userid
 * @param int $courseid
 * @return array
 */
function local_audit_get_quiz_attempts(int $userid, int $courseid): array {
    global $DB;

    $conditions = ['u.deleted = 0'];
    $params     = [];

    if ($userid > 0) {
        $conditions[] = 'qa.userid = :userid';
        $params['userid'] = $userid;
    }
    if ($courseid > 0) {
        $conditions[] = 'q.course = :courseid';
        $params['courseid'] = $courseid;
    }

    $where = implode(' AND ', $conditions);

    $sql = "SELECT qa.id           AS attemptid,
                   qa.userid,
                   qa.attempt      AS attemptnum,
                   qa.state,
                   qa.timestart,
                   qa.timefinish,
                   qa.sumgrades,
                   q.sumgrades     AS maxsumgrades,
                   q.grade         AS maxgrade,
                   u.firstname,
                   u.lastname,
                   u.firstnamephonetic,
                   u.lastnamephonetic,
                   u.middlename,
                   u.alternatename,
                   u.username,
                   u.email,
                   u.suspended,
                   q.id            AS quizid,
                   q.name          AS quizname,
                   q.course        AS courseid,
                   c.fullname      AS coursename,
                   c.shortname     AS courseshortname,
                   cm.id           AS cmid
              FROM {quiz_attempts} qa
              JOIN {user}           u  ON  u.id       = qa.userid
              JOIN {quiz}           q  ON  q.id       = qa.quiz
              JOIN {course}         c  ON  c.id       = q.course
              JOIN {course_modules} cm ON  cm.course  = q.course
                                      AND  cm.instance = q.id
                                      AND  cm.module   = (SELECT id FROM {modules} WHERE name = 'quiz')
                                      AND  cm.visible = 1
                                      AND  cm.deletioninprogress = 0
             WHERE {$where}
          ORDER BY c.fullname, q.name, u.lastname, u.firstname, qa.attempt";

    return $DB->get_records_sql($sql, $params);
}

/**
 * Etiqueta HTML para el estado de un intento de quiz.
 *
 * @param string|null $state
 * @return string HTML
 */
function local_audit_quiz_state_label(?string $state): string {
    switch ($state) {
        case 'finished':
            return html_writer::tag('span',
                get_string('quizstatefinished', 'local_audit'),
                ['class' => 'badge badge-success bg-success text-white']);
        case 'inprogress':
            return html_writer::tag('span',
                get_string('quizstateinprogress', 'local_audit'),
                ['class' => 'badge badge-warning bg-warning text-dark']);
        case 'abandoned':
            return html_writer::tag('span',
                get_string('quizstateabandoned', 'local_audit'),
                ['class' => 'badge badge-danger bg-danger text-white']);
        default:
            return html_writer::tag('span',
                $state ?? '—',
                ['class' => 'badge badge-secondary bg-secondary text-white']);
    }
}

/**
 * Etiqueta de texto plano para el estado de un intento de quiz (para CSV).
 *
 * @param string|null $state
 * @return string
 */
function local_audit_quiz_state_text(?string $state): string {
    switch ($state) {
        case 'finished':    return get_string('quizstatefinished',    'local_audit');
        case 'inprogress':  return get_string('quizstateinprogress',  'local_audit');
        case 'abandoned':   return get_string('quizstateabandoned',   'local_audit');
        default:            return $state ?? '';
    }
}

/**
 * Formatea la puntuación de un intento (sumgrades / maxsumgrades).
 *
 * @param stdClass $attempt
 * @return string
 */
function local_audit_quiz_grade(stdClass $attempt): string {
    if ($attempt->maxsumgrades == 0 || $attempt->sumgrades === null) {
        return '—';
    }
    return round($attempt->sumgrades, 2) . ' / ' . round($attempt->maxsumgrades, 2);
}

// ── Foros ─────────────────────────────────────────────────────────────────

/**
 * Devuelve los posts de foro filtrados por usuario y/o curso.
 * Incluye usuarios suspendidos; excluye eliminados.
 *
 * @param int $userid
 * @param int $courseid
 * @return array
 */
function local_audit_get_forum_posts(int $userid, int $courseid): array {
    global $DB;

    $conditions = ['u.deleted = 0', 'fp.deleted = 0'];
    $params     = [];

    if ($userid > 0) {
        $conditions[] = 'fp.userid = :userid';
        $params['userid'] = $userid;
    }
    if ($courseid > 0) {
        $conditions[] = 'f.course = :courseid';
        $params['courseid'] = $courseid;
    }

    $where = implode(' AND ', $conditions);

    $sql = "SELECT fp.id           AS postid,
                   fp.userid,
                   fp.created,
                   fp.modified,
                   fp.subject      AS postsubject,
                   fp.message,
                   u.firstname,
                   u.lastname,
                   u.firstnamephonetic,
                   u.lastnamephonetic,
                   u.middlename,
                   u.alternatename,
                   u.username,
                   u.email,
                   u.suspended,
                   fd.id           AS discussionid,
                   fd.name         AS discussionname,
                   f.id            AS forumid,
                   f.name          AS forumname,
                   f.course        AS courseid,
                   c.fullname      AS coursename,
                   c.shortname     AS courseshortname,
                   cm.id           AS cmid
              FROM {forum_posts}       fp
              JOIN {user}              u  ON  u.id       = fp.userid
              JOIN {forum_discussions} fd ON  fd.id      = fp.discussion
              JOIN {forum}             f  ON  f.id       = fd.forum
              JOIN {course}            c  ON  c.id       = f.course
              JOIN {course_modules}    cm ON  cm.course  = f.course
                                         AND  cm.instance = f.id
                                         AND  cm.module   = (SELECT id FROM {modules} WHERE name = 'forum')
                                         AND  cm.visible = 1
                                         AND  cm.deletioninprogress = 0
             WHERE {$where}
          ORDER BY c.fullname, f.name, fp.created DESC";

    return $DB->get_records_sql($sql, $params);
}

// ── Zoom ──────────────────────────────────────────────────────────────────

/**
 * Comprueba si el informe de conexiones de Course Radar está disponible.
 *
 * El tiempo en directo y el de grabación salen de ahí, no de DetalleSesion.
 *
 * @return bool
 */
function local_audit_zoom_available(): bool {
    if (!get_config('local_audit', 'showzoom')) {
        return false;
    }
    return class_exists('\report_courseradar\conexiones_client')
        && \report_courseradar\conexiones_client::is_configured();
}

/**
 * Devuelve las clases de un usuario en un curso, con el tiempo del informe.
 *
 * Cada elemento conserva la forma que ya pinta la pestaña Tiempo:
 * fechaInicio, tiempoSesion (directo) y grabaciones[].tiempoVisto (grabación).
 * Las dos cifras salen de POST /Informes/GetInformeConexionesAlumno,
 * tipo 1 y tipo 2. El día es el de la clase.
 *
 * @param int $userid
 * @param int $courseid  Obligatorio > 0.
 * @param int $mintime   Inicio del rango, inclusive (0 = sin límite).
 * @param int $maxtime   Día final, inclusive (0 = sin límite). El selector
 *                       guarda las 00:00 de ese día.
 * @return array
 */
function local_audit_get_zoom_sessions(int $userid, int $courseid, int $mintime = 0, int $maxtime = 0): array {
    if (!local_audit_zoom_available() || $courseid <= 0) {
        return [];
    }
    try {
        $course = get_course($courseid);
        $user = \core_user::get_user($userid, '*', MUST_EXIST);
        $client = \report_courseradar\conexiones_client::class;
        $livereport = $client::fetch_tipo($course, $user, $client::TIPO_DIRECTO);
        $delayedreport = $client::fetch_tipo($course, $user, $client::TIPO_DIFERIDO);
        if (empty($livereport['ok']) && empty($delayedreport['ok'])) {
            return [];
        }
        $classes = $client::sessions_from_informe(
            !empty($livereport['ok']) ? ($livereport['rows'] ?? []) : [],
            !empty($delayedreport['ok']) ? ($delayedreport['rows'] ?? []) : []
        );
    } catch (\Throwable $e) {
        return [];
    }

    $sessions = [];
    foreach ($classes as $class) {
        $live = (int)($class['live'] ?? 0);
        $delayed = (int)($class['delayed'] ?? 0);
        if ($live <= 0 && $delayed <= 0) {
            continue;
        }
        $start = local_audit_class_timestamp((string)($class['when'] ?? ''), (string)($class['start'] ?? ''));
        if ($start <= 0) {
            continue;
        }
        if ($mintime > 0 && $start < $mintime) {
            continue;
        }
        // El selector de fecha guarda las 00:00 del día final.
        if ($maxtime > 0 && $start >= ($maxtime + DAYSECS)) {
            continue;
        }
        $recordings = [];
        if ($delayed > 0) {
            $recordings[] = ['tiempoVisto' => $delayed];
        }
        $sessions[] = [
            'fechaInicio'  => $start,
            'tiempoSesion' => $live,
            'grabaciones'  => $recordings,
        ];
    }
    return $sessions;
}

/**
 * Timestamp de una clase del informe (día d/m/Y y hora H:i) en Europe/Madrid.
 *
 * @param string $when
 * @param string $start
 * @return int 0 si el día no se puede leer.
 */
function local_audit_class_timestamp(string $when, string $start): int {
    if (!preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', trim($when), $day)) {
        return 0;
    }
    $hour = 0;
    $minute = 0;
    if (preg_match('/^(\d{1,2}):(\d{2})/', trim($start), $clock)) {
        $hour = (int)$clock[1];
        $minute = (int)$clock[2];
    }
    $dt = \DateTime::createFromFormat(
        '!Y-n-j H:i',
        sprintf('%04d-%d-%d %02d:%02d', (int)$day[3], (int)$day[2], (int)$day[1], $hour, $minute),
        new \DateTimeZone('Europe/Madrid')
    );
    return $dt ? $dt->getTimestamp() : 0;
}

/**
 * Calcula el total de segundos Zoom: tiempo en directo + grabaciones vistas.
 *
 * @param array $zoom_sessions  Resultado de local_audit_get_zoom_sessions().
 * @return int
 */
function local_audit_zoom_total_secs(array $zoom_sessions): int {
    $total = 0;
    foreach ($zoom_sessions as $s) {
        // tiempoSesion y tiempoVisto llegan ya en segundos.
        $total += (int)($s['tiempoSesion'] ?? 0);
        foreach ($s['grabaciones'] ?? [] as $g) {
            $total += $g['tiempoVisto'] ?? 0;
        }
    }
    return $total;
}

/**
 * Formatea segundos como H h M min (reutiliza format_dedication si está disponible).
 *
 * @param int $secs
 * @return string
 */
function local_audit_format_secs(int $secs): string {
    if (local_audit_dedication_available()) {
        return \block_dedication\lib\utils::format_dedication($secs);
    }
    $h = intdiv($secs, 3600);
    $m = intdiv($secs % 3600, 60);
    return ($h ? "{$h}h " : '') . "{$m}min";
}

/**
 * Devuelve todos los tiempos de dedicación de un conjunto de usuarios,
 * opcionalmente filtrados por curso y rango de fechas.
 *
 * @param int[] $userids  Array de IDs de usuario.
 * @param int   $courseid 0 = todos los cursos matriculados.
 * @param int   $mintime  Timestamp de inicio (0 = sin límite).
 * @param int   $maxtime  Timestamp de fin   (0 = sin límite).
 * @return array  Fila por usuario×curso con userid, name fields, courseid, timesecs, etc.
 */
function local_audit_get_group_dedication(array $userids, int $courseid = 0, int $mintime = 0, int $maxtime = 0): array {
    global $DB;

    if (!local_audit_dedication_available() || empty($userids)) {
        return [];
    }

    [$insql, $inparams] = $DB->get_in_or_equal($userids);
    $members = $DB->get_records_sql(
        "SELECT u.id, u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic,
                u.middlename, u.alternatename, u.username, u.suspended
           FROM {user} u
          WHERE u.deleted = 0 AND u.id $insql
       ORDER BY u.lastname, u.firstname",
        $inparams
    );

    if (empty($members)) {
        return [];
    }

    $result = [];
    foreach ($members as $user) {
        $dedication = local_audit_get_dedication($user->id, $courseid, $mintime, $maxtime);
        foreach ($dedication as $d) {
            $row                    = new stdClass();
            $row->userid            = (int)$user->id;
            $row->firstname         = $user->firstname;
            $row->lastname          = $user->lastname;
            $row->firstnamephonetic = $user->firstnamephonetic;
            $row->lastnamephonetic  = $user->lastnamephonetic;
            $row->middlename        = $user->middlename;
            $row->alternatename     = $user->alternatename;
            $row->username          = $user->username;
            $row->suspended         = $user->suspended;
            $row->courseid          = $d->courseid;
            $row->coursename        = $d->coursename;
            $row->shortname         = $d->shortname;
            $row->timesecs          = $d->timesecs;
            $row->timeformatted     = $d->timeformatted;
            $row->sessioncount      = count($d->sessions);
            $result[] = $row;
        }
    }
    return $result;
}
