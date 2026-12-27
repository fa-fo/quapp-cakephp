<?php

namespace App\Controller\Component;

use App\Model\Entity\Group;
use App\Model\Entity\Match4;
use App\Model\Entity\Round;
use App\Model\Entity\TeamYear;
use Cake\Controller\Component;
use Cake\Datasource\FactoryLocator;
use Cake\I18n\DateTime;
use Cake\ORM\Query\SelectQuery;

/**
 * @property CacheComponent $Cache
 * @property GroupGetComponent $GroupGet
 * @property PlayOffComponent $PlayOff
 */
class MatchGetComponent extends Component
{
    protected array $components = ['Cache', 'GroupGet', 'PlayOff'];

    public function getMatchesByGroup(array $group): array
    {
        $rounds = FactoryLocator::get('Table')->get('Rounds')->find('all', array(
            'fields' => array('id', 'timeStartDay' . $group['day_id'], 'autoUpdateResults'),
            'order' => array('id' => 'ASC')
        ))->all();

        foreach ($rounds as $round) {
            /**
             * @var Round $round
             */
            $conditionsArray = array(
                'group_id' => $group['id'],
                'round_id' => $round->id,
            );

            $round->matches = $this->getMatches($conditionsArray);
        }

        return $rounds->toArray();
    }

    public function getMatchesByTeam(int $team_id, int $year_id, int $day_id, int $adminView = 0): array
    {
        $showTime = $this->getScheduleShowTime($year_id, $day_id, $adminView);
        if ($showTime !== 0) {
            $return['showTime'] = $showTime;
        } else {
            $conditionsArray = array(
                'Groups.year_id' => $year_id,
                'Groups.day_id' => $day_id,
                'OR' => array(
                    'team1_id' => $team_id,
                    'team2_id' => $team_id,
                    'refereeTeam_id' => $team_id,
                    'refereeTeamSubst_id' => $team_id,
                )
            );

            $return['matches'] = $team_id ? $this->getMatches($conditionsArray) : false;

            $groupteam = FactoryLocator::get('Table')->get('GroupTeams')->find('all', array(
                'contain' => array('Groups' => array('fields' => array('id', 'year_id', 'day_id'))),
                'conditions' => array('team_id' => $team_id, 'Groups.year_id' => $year_id, 'Groups.day_id' => $day_id),
            ))->first();

            if ($groupteam) {
                $group = FactoryLocator::get('Table')->get('Groups')->find()->where(['id' => $groupteam['group_id']])->first();
                /**
                 * @var Group $group
                 */
                $return['group']['group_id'] = $group->get('id');
                $return['group']['group_name'] = $group->get('name');
                $refGroup = $this->GroupGet->getRefereeGroup($group);
                $return['referee_group_name'] = $refGroup?->get('name');
            }
        }

        return $return;
    }

    public function getMatches(array $conditionsArray, int $includeLogs = 0, int $sortBy = 1, int $adminView = 0): array|false
    {
        $query = FactoryLocator::get('Table')->get('Matches')->find('all', array(
            'contain' => array(
                'Rounds',
                'Groups' => array('fields' => array('group_name' => 'Groups.name', 'day_id')),
                'Groups.Years',
                'Sports' => array('fields' => array('id', 'name', 'code', 'goalFactor')),
                'Teams1' => array('fields' => array('name')),
                'Teams2' => array('fields' => array('name')),
                'Teams3' => array('fields' => array('name')),
                'Teams4' => array('fields' => array('name')),
            ),
            'conditions' => $conditionsArray,
            'order' => array('Rounds.id' => 'ASC', ($sortBy ? 'Sports.id' : 'Matches.id') => 'ASC', 'Matches.id' => 'ASC')
        ));
        /**
         * @var SelectQuery $query
         */

        $count = $query->count();

        if ($count > 0) {
            $settings = $this->Cache->getSettings();
            $matches = $query->formatResults(function (\Cake\Collection\CollectionInterface $results) use ($conditionsArray, $includeLogs, $adminView, $settings) {
                return $results->map(function ($row) use ($conditionsArray, $includeLogs, $adminView, $settings) {
                    //Adding Calculated Fields
                    if (!isset($row['teams3'])) {
                        $row['teams3'] = array('name' => '-'); // needed!
                    }

                    // Start time
                    if ($row['group']['year']['day' . $row['group']['day_id']]) {
                        $s1 = ($row['group']['year']['day' . $row['group']['day_id']])->i18nFormat('yyyy-MM-dd');
                        $s2 = ($row['round']['timeStartDay' . $row['group']['day_id']])->i18nFormat('HH:mm:ss');
                        $row['matchStartTime'] = $s1 . ' ' . $s2;
                    }

                    if (!$row['round']['autoUpdateResults']
                        && $row['group']['year']['id'] == $settings['currentYear_id']
                        && !$adminView
                        && !$settings['alwaysAutoUpdateResults']
                        && $row['group']['day_id'] == $settings['currentDay_id']) {

                        $row['resultGoals1'] = null;
                        $row['resultGoals2'] = null;
                        $row['resultTrend'] = null;
                        $row['resultAdmin'] = 0;
                    } else {
                        $row['round']['autoUpdateResults'] = 1;
                    }

                    if ($row['group']['year']['id'] == $settings['currentYear_id']) {
                        $row['isTest'] = $settings['isTest'];
                    }

                    // no need
                    unset($row['group']['year']['teamsCount']);
                    unset($row['group']['year']['daysCount']);
                    unset($row['group']['year']['day1']);
                    unset($row['group']['year']['day2']);
                    unset($row['round']['timeStartDay1']);
                    unset($row['round']['timeStartDay2']);

                    unset($row['refereePIN']); // security issue

                    if ($adminView) {
                        $refereeTy = FactoryLocator::get('Table')->get('TeamYears')->find('all', array('conditions' => array('team_id' => ($row['refereeTeam_id'] ?? 0), 'year_id' => $row['group']['year']['id'])))->first();
                        /**
                         * @var TeamYear|null $refereeTy
                         */
                        $row['isRefereeCanceled'] = $refereeTy ? $refereeTy->get('canceled') : 1;
                    }

                    if (!$includeLogs) {
                        unset($row['sport']['goalFactor']); // no need
                    }

                    $row['isTime2login'] = 0;

                    if ($row['matchStartTime']) {
                        $stime = DateTime::createFromFormat('Y-m-d H:i:s', $row['matchStartTime']);
                        $now = DateTime::now();

                        if ($settings['useLiveScouting']) {
                            $row['isTime2login'] = $now > $stime->subMinutes($settings['time2LoginMinsBeforeFrom']) && $now < $stime->addMinutes($settings['time2LoginMinsAfterUntil']) ? 1 : 0;

                            if ($row['isTest']) {
                                $row['isTime2login'] = 1;

                                // set test time for isTime2...
                                $s3 = DateTime::now()->i18nFormat('yyyy-MM-dd HH:');
                                $s4 = DateTime::now()->i18nFormat('mm');
                                $mt = $s3 . ((int)$s4 > 29 ? '30' : '00') . ':00'; // set to full half hour
                                $stime = DateTime::createFromFormat('Y-m-d H:i:s', $mt);
                            }
                        }
                        if ($includeLogs) {
                            $row['isTime2swapSides'] = ($now > $stime->addMinutes($settings['time2MatchEndMinAfterFrom'] / 2) && $now < $stime->addMinutes($settings['time2MatchEndMinAfterFrom'] / 2 + 1)) ? 1 : 0;
                            $row['isTime2matchEnd'] = ($now > $stime->addMinutes($settings['time2MatchEndMinAfterFrom'])) ? 1 : 0;
                            $row['isTime2confirm'] = ($now > $stime->addMinutes($settings['time2ConfirmMinsAfterFrom']) && $now < $stime->addMinutes($settings['time2ConfirmMinsAfterUntil']))
                                ? 1
                                : ($row['isTest'] && !$settings['useLiveScouting'] ? 1 : 0);
                        }
                    }

                    if ((($conditionsArray['OR']['refereeTeam_id'] ?? 0) > 0
                            && $conditionsArray['OR']['refereeTeam_id'] == $row['refereeTeam_id'])
                        || (($conditionsArray['OR']['refereeTeamSubst_id'] ?? 0) > 0
                            && $conditionsArray['OR']['refereeTeamSubst_id'] == $row['refereeTeamSubst_id'])) {
                        $row['isRefereeJob'] = 1;

                        if ($row['isTime2login'] && !$includeLogs) {
                            $row['isRefereeJobLoginRequired'] = $this->wasLoggedIn($row['id']) ? 0 : 1;
                        }
                    }

                    if ($includeLogs) {
                        $logs = $this->getLogs($row['id']);
                        $row['logsCalc'] = $logs['calc'] ?? array();
                        $row['logsCalc']['isLoggedIn'] = $row['logsCalc']['isLoggedIn'] ?? 0;
                        $row['logsCalc']['isResultConfirmed'] = $row['logsCalc']['isResultConfirmed'] ?? ($row['resultTrend'] !== null ? 1 : 0);

                        if ($adminView) {
                            $row['isResultOk'] = $this->isResultOk($row->toArray()) ? 1 : 0;
                        }
                    }

                    if (!$adminView && $this->getController()->getName() !== 'MatcheventLogs') {
                        unset($row['remarks']);
                    }

                    if ($row['isPlayOff'] > 0) {
                        $row['playOffName'] = $this->PlayOff->getPlayOffName($row['isPlayOff']);
                    }

                    return $row;
                });
            })->toArray();

            if ($sortBy == 2) { // non-midday rounds first: for changeTeams function
                usort($matches, function ($a, $b) {
                    return abs($b['round']['id'] - 8.5) <=> abs($a['round']['id'] - 8.5);
                });
            } else if ($sortBy == 3) { // midday rounds first: for changeTeams function
                usort($matches, function ($a, $b) {
                    return abs($a['round']['id'] - 8.5) <=> abs($b['round']['id'] - 8.5);
                });
            } else if ($sortBy == 4) { // last rounds first: for admin remarks view
                usort($matches, function ($a, $b) {
                    return $b['matchStartTime'] <=> $a['matchStartTime'];
                });
            } else { // regular sort: matchStartTime
                usort($matches, function ($a, $b) {
                    return $a['matchStartTime'] <=> $b['matchStartTime'];
                });
            }
        } else {
            $matches = false;
        }

        return $matches;
    }

    public function getLogs(int $match_id): bool|array
    {
        $query = FactoryLocator::get('Table')->get('MatcheventLogs')->find('all', array(
            'contain' => array(
                'Matchevents' => array('fields' => array('code', 'name', 'playerFouledOutAfter', 'playerFoulSuspMinutes', 'showOnSportsOnly'))
            ),
            'conditions' => array('MatcheventLogs.match_id' => $match_id, 'MatcheventLogs.canceled' => 0),
            'order' => array('MatcheventLogs.id' => 'ASC')
        ));

        $count = $query->count();

        if ($count > 0) {
            $logs = $query->toArray();
            $logs['calc'] = $this->getCalcFromLogs($logs);
        } else {
            $logs = false;
        }

        return $logs;
    }

    /**
     * @param array $logs
     * @return array<string, mixed>
     */
    private function getCalcFromLogs(array $logs): array
    {
        $calc = [
            'maxOffset' => 0,
            'minOffset' => 9999,
            'photos' => [],
            'score' => [],
        ];

        /** @var array<string, array<int, array<int|string, int>>> $counts */
        $counts = [];
        /** @var array<string, array<int, array<int|string, array<int, int|float>>>> $reEntryTimes */
        $reEntryTimes = [];
        $foulNames = [];

        $offsetCount = 0;
        $allOffset = 0;
        $lastAliveTime = null;
        $matcheventFoulPersonal = false;

        foreach ($logs as $l) {
            if (!isset($l['matchevent'])) {
                continue;
            }

            $event = $l['matchevent'];
            $code = (string)$event->code;
            $teamId = (int)($l['team_id'] ?? 0);

            // Adding calculated fields
            if ($teamId > 0) {
                $calc['score'][$teamId] ??= 0;

                if (str_contains($code, 'FOUL_')) { // Card and foul score
                    $calc['foulOutLogIds'] ??= [];
                    $calc['doubleYellowLogIds'] ??= [];

                    $player = $l['playerNumber'];

                    $counts[$code][$teamId] ??= []; // entry without _V2

                    $code .= '_V2';
                    $counts[$code][$teamId][$player] ??= 0;
                    $foulNames[$code] = $event->name;

                    if ($event->showOnSportsOnly == 1) { // BB only
                        $counts['FOUL_PERSONAL_V2'][$teamId][$player] ??= 0; // needed for later increment

                        if (str_starts_with($code, 'FOUL_PERSONAL')) {
                            $matcheventFoulPersonal = $event;
                        }

                        // add tech. foul to pers. foul count, only if not fouled out yet
                        if (
                            str_starts_with($code, 'FOUL_TECH_FLAGR')
                            && $counts['FOUL_PERSONAL_V2'][$teamId][$player] >= 0
                        ) {
                            $counts['FOUL_PERSONAL_V2'][$teamId][$player]++;
                        }
                    }

                    if ($counts[$code][$teamId][$player] >= 0) { // add only if not fouled out yet
                        $counts[$code][$teamId][$player]++;
                    }

                    if (
                        $event->playerFouledOutAfter
                        && $counts[$code][$teamId][$player] >= $event->playerFouledOutAfter
                    ) {
                        // negative value as marker for fouled-out players
                        $counts[$code][$teamId][$player] *= -1;
                        $calc['foulOutLogIds'][] = $l['id'];
                    }

                    // needed for case PF+PF+TF
                    if (
                        $event->showOnSportsOnly == 1
                        && $matcheventFoulPersonal
                        && $counts['FOUL_PERSONAL_V2'][$teamId][$player] >= $matcheventFoulPersonal->playerFouledOutAfter
                    ) {
                        $counts['FOUL_PERSONAL_V2'][$teamId][$player] *= -1;
                        $calc['foulOutLogIds'][] = $l['id'];
                    }

                    if (
                        str_starts_with($code, 'FOUL_CARD_YELLOW')
                        && $counts[$code][$teamId][$player] > 1
                    ) {
                        $calc['doubleYellowLogIds'][] = $l['id'];
                    }

                    if ($event->playerFoulSuspMinutes) { // Fouls with suspension
                        $rtime = DateTime::createFromFormat('Y-m-d H:i:s', $l['datetimeSent']->i18nFormat('yyyy-MM-dd HH:mm:ss'));
                        $rtime = $rtime->addMinutes($event->playerFoulSuspMinutes);

                        if ($rtime > DateTime::now()) {
                            $reEntryTimes[$code][$teamId][$player][$l['id']] = $rtime->diffInSeconds(DateTime::now());
                        }
                    }
                }
            }

            switch ($code) {
                case 'LOGIN':
                    $calc['isLoggedIn'] = 1;
                    $calc['wasLoggedIn'] = 1;
                    break;
                case 'ON_PLACE_REF':
                    $calc['isRefereeOnPlace'] = 1;
                    break;
                case 'ON_PLACE_TEAM1':
                    $calc['isTeam1OnPlace'] = 1;
                    break;
                case 'ON_PLACE_TEAM2':
                    $calc['isTeam2OnPlace'] = 1;
                    break;
                case 'MATCH_START':
                    $calc['isMatchStarted'] = 1;
                    $calc['isMatchLive'] = 1;
                    break;
                case 'MATCH_END':
                    $calc['isMatchLive'] = 0;
                    $calc['isMatchEnded'] = 1;
                    break;
                case 'RESULT_WIN_NONE':
                    $calc['teamWon'] = 0; // Remis
                    break;
                case 'RESULT_WIN_TEAM1':
                    $calc['teamWon'] = 1;
                    break;
                case 'RESULT_WIN_TEAM2':
                    $calc['teamWon'] = 2;
                    break;
                case 'MATCH_CONCLUDE':
                    $calc['isMatchConcluded'] = 1;
                    $calc['isMatchLive'] = 0;
                    $calc['isMatchEnded'] = 1;
                    break;
                case 'RESULT_CONFIRM':
                    $calc['isResultConfirmed'] = 1;
                    $calc['isMatchConcluded'] = 1;
                    $calc['isMatchStarted'] = 1; // ! needed
                    $calc['isMatchLive'] = 0;
                    $calc['isMatchEnded'] = 1;
                    break;
                case 'PHOTO_UPLOAD':
                    $calc['photos'][] = ['id' => $l['id'], 'checked' => $l['playerNumber']];
                    break;
                case 'LOGOUT':
                    $calc['isLoggedIn'] = 0; // sic!
                    break;
                case 'GOAL_1POINT':
                case 'GOAL_2POINT':
                case 'GOAL_3POINT':
                    if ($teamId > 0) {
                        // the digit at position 5 is the number of points
                        $calc['score'][$teamId] += (int)$code[5];
                    }
                    break;
            }

            $calc['isMatchReadyToStart'] = (int)($calc['isRefereeOnPlace'] ?? 0)
                * (int)($calc['isTeam1OnPlace'] ?? 0)
                * (int)($calc['isTeam2OnPlace'] ?? 0);

            if ($l['datetimeSent']) {
                $offset = $l['datetime']->diffInSeconds($l['datetimeSent']) % 3600; // clear timezone difference by modulus
                if ($offset < 1000) { // ignore offsets like 3599
                    $offsetCount++;
                    $calc['maxOffset'] = max($calc['maxOffset'], $offset);
                    $calc['minOffset'] = min($calc['minOffset'], $offset);
                    $allOffset += $offset;
                }
                $lastAliveTime = $l['datetime'];
            }
        }

        if ($lastAliveTime !== null) {
            $setting = $this->Cache->getSettings();
            $aliveDiff = $lastAliveTime->diffInSeconds(DateTime::now());
            $calc['isLoggedIn'] = (int)($aliveDiff < ($setting['autoLogoutSecsAfter'] ?? 60))
                * (int)($calc['isLoggedIn'] ?? 0);
        }

        $calc['avgOffset'] = $offsetCount > 0 ? round($allOffset / $offsetCount, 2) : 0;

        // merge foul data into the result
        foreach ($counts as $key => $teams) {
            $entry = [];
            foreach ($teams as $team => $players) {
                $entry[$team] = [];
                foreach ($players as $player => $count) {
                    $entry[$team][$player] = ['count' => $count];
                    if (isset($reEntryTimes[$key][$team][$player])) {
                        $entry[$team][$player]['reEntryTime'] = $reEntryTimes[$key][$team][$player];
                    }
                }
            }
            if (isset($foulNames[$key])) {
                $entry['name'] = $foulNames[$key];
            }
            $calc[$key] = $entry;
        }

        return $calc;
    }

    private function wasLoggedIn(int $match_id): int
    {
        return FactoryLocator::get('Table')->get('MatcheventLogs')->find('all', array(
            'conditions' => array('Matchevents.code' => 'LOGIN', 'match_id' => $match_id),
            'contain' => array('Matchevents')
        ))->count();
    }

    private function isResultOk(array $row): bool
    {
        return !!(
            isset($row['logsCalc']['teamWon']) &&
            (($row['logsCalc']['teamWon'] === 0 &&
                    (!isset($row['logsCalc']['score']) ||
                        (int)($row['logsCalc']['score'][$row['team1_id']] ?? 0) == (int)($row['logsCalc']['score'][$row['team2_id']] ?? 0)))
                ||
                ($row['logsCalc']['teamWon'] === 1 && isset($row['logsCalc']['score']) &&
                    (int)($row['logsCalc']['score'][$row['team1_id']] ?? 0) > (int)($row['logsCalc']['score'][$row['team2_id']] ?? 0))
                ||
                ($row['logsCalc']['teamWon'] === 2 && isset($row['logsCalc']['score']) &&
                    (int)($row['logsCalc']['score'][$row['team1_id']] ?? 0) < (int)($row['logsCalc']['score'][$row['team2_id']] ?? 0)
                )
            ));
    }

    public function getScheduleShowTime(int $year_id, int $day_id, int $adminView = 0): int|DateTime
    {
        $settings = $this->Cache->getSettings();

        if ($settings['showScheduleHoursBefore'] == 0) {
            return 0; // show Schedule
        }

        $currentYear = $this->Cache->getCurrentYear()->toArray();
        $stime = DateTime::createFromFormat('Y-m-d H:i:s', $currentYear['day' . $settings['currentDay_id']]->i18nFormat('yyyy-MM-dd HH:mm:ss'));
        $showTime = $stime->subHours($settings['showScheduleHoursBefore']);
        $now = DateTime::now();

        if ($now > $showTime || $currentYear['id'] != $year_id || $settings['currentDay_id'] != $day_id || $settings['isTest'] || $adminView) {
            return 0; // show Schedule
        }
        return $showTime; // do not show schedule
    }

    public function isRefereePref(\Cake\ORM\Entity $match, int $newRefereeTeam_id = 0): bool
    {
        /**
         * @var Match4 $match
         */
        $pref = null;

        if ($match->refereeTeam_id || $newRefereeTeam_id) {
            $settings = $this->Cache->getSettings();

            $teamYear = FactoryLocator::get('Table')->get('TeamYears')->find('all', array(
                'conditions' => array('team_id' => $newRefereeTeam_id ?: $match->refereeTeam_id, 'year_id' => $settings['currentYear_id'])
            ))->first();

            $pref = $teamYear?->refereePref;
        }

        return is_null($pref) || str_contains((string)$pref, (string)$match->sport->id);
    }

    public function countTeamRefereeBySport(int $newRefereeTeam_id, int $sport_id): int
    {
        $settings = $this->Cache->getSettings();

        $conditionsArray = array(
            'Groups.year_id' => $settings['currentYear_id'],
            'Groups.day_id' => $settings['currentDay_id'],
            'refereeTeam_id' => $newRefereeTeam_id,
            'sport_id' => $sport_id,
            'Matches.canceled' => 0,
        );

        return FactoryLocator::get('Table')->get('Matches')->find('all', array(
            'contain' => array('Groups'),
            'conditions' => $conditionsArray,
        ))->count();
    }

    public function countTeamJobsByRound(int $team_id, int $round_id): int
    {
        $settings = $this->Cache->getSettings();

        $conditionsArray = array(
            'Groups.year_id' => $settings['currentYear_id'],
            'Groups.day_id' => $settings['currentDay_id'],
            'round_id' => $round_id,
            'OR' => array(
                'team1_id' => $team_id,
                'team2_id' => $team_id,
                'refereeTeam_id' => $team_id,
            ),
            'Matches.canceled' => 0,
        );

        return FactoryLocator::get('Table')->get('Matches')->find('all', array(
            'contain' => array('Groups'),
            'conditions' => $conditionsArray,
        ))->count();
    }

    public function getMatchCountUnconfirmedByRound(int $round_id, array $settings): int
    {
        $conditionsArray = array(
            'Groups.year_id' => $settings['currentYear_id'],
            'Groups.day_id' => $settings['currentDay_id'],
            'round_id' => $round_id,
            'resultTrend IS' => null,
        );

        return FactoryLocator::get('Table')->get('Matches')->find('all', array(
            'contain' => array('Groups'),
            'conditions' => $conditionsArray,
        ))->count();
    }
}
