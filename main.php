<?php
class purpur_downloads_api_v2{
    public static function getLatest(string $projectName):bool{
        mklog(1, 'Downloading the latest version of ' . $projectName);

        $latestVersion = self::getLatestVersion($projectName);
        if(!is_string($latestVersion)){
            mklog(2, 'Failed to get latest version of ' . $projectName . ' due to a version issue');
            return false;
        }

        $latestBuild = self::getLatestBuild($projectName, $latestVersion);
        if(!is_int($latestBuild)){
            mklog(2, 'Failed to get latest version of ' . $projectName . ' due to a build issue');
            return false;
        }

        return self::downloadJar($projectName, $latestVersion, $latestBuild);
    }
    public static function listBuilds(string $projectName, string $version):array|false{
        $buildsInfo = self::getBuildsInfo($projectName, $version);
        if(!is_array($buildsInfo)){
            mklog(2, 'Failed to list builds for ' . $projectName . '/' . $version);
            return false;
        }

        return array_values($buildsInfo['builds']['all']);
    }
    public static function getLatestBuild(string $projectName, string $version):int|false{
        $buildsInfo = self::getBuildsInfo($projectName, $version);
        if(!is_array($buildsInfo)){
            mklog(2, 'Failed to get latest build for ' . $projectName . '/' . $version);
            return false;
        }

        // The API names its latest build, otherwise use the highest number listed.
        $latest = $buildsInfo['builds']['latest'] ?? null;
        if(is_numeric($latest)){
            return (int) $latest;
        }
        if(empty($buildsInfo['builds']['all'])){
            mklog(2, 'There are no builds for ' . $projectName . '/' . $version);
            return false;
        }
        return (int) max($buildsInfo['builds']['all']);
    }
    public static function listVersions(string $projectName):array|false{
        if(!self::isValidName($projectName)){
            return false;
        }
        $apiUrl = self::apiUrl();
        if($apiUrl === null){
            return false;
        }

        $project = json::readFile($apiUrl . "/" . $projectName);
        if(!is_array($project) || !isset($project['versions']) || !is_array($project['versions'])){
            mklog(2, 'Failed to get project information for ' . $projectName);
            return false;
        }

        return $project['versions'];
    }
    public static function getLatestVersion(string $projectName):string|false{
        $projectVersions = self::listVersions($projectName);
        if(!is_array($projectVersions)){
            mklog(2, 'Failed to get latest version for ' . $projectName . ' due to a version list error');
            return false;
        }

        // Release versions only (1.21.4, 26.3...), compared number by number.
        $latest = null;
        foreach($projectVersions as $version){
            if(is_string($version) && preg_match('/^\d+(\.\d+)*$/', $version) === 1 && ($latest === null || version_compare($version, $latest, '>'))){
                $latest = $version;
            }
        }

        if($latest === null){
            mklog(2, 'Failed to get latest version for ' . $projectName . ' as there are no available versions');
            return false;
        }
        return $latest;
    }
    public static function filePath(string $projectName, string $version, int $build, bool $autoDownload=true):bool|string{
        $jarPath = self::jarFile($projectName, $version, $build);
        if($jarPath === null){
            return false;
        }

        if(is_file($jarPath)){
            return $jarPath;
        }

        if(!$autoDownload){
            mklog(2, 'Cannot get filepath for ' . $projectName . '/' . $version . '/' . $build . ' as it is not already downloaded and downloading has been disabled');
            return false;
        }

        if(self::downloadJar($projectName, $version, $build) && is_file($jarPath)){
            return $jarPath;
        }

        mklog(2, 'Failed to get filepath for ' . $projectName . '/' . $version . '/' . $build . ' as it could not be downloaded');
        return false;
    }
    public static function downloadJar(string $projectName, string $version, int $build):bool{
        $jarPath = self::jarFile($projectName, $version, $build);
        $apiUrl = self::apiUrl();
        if($jarPath === null || $apiUrl === null){
            return false;
        }
        if(is_file($jarPath)){
            return true;
        }

        //Projects
        $onlineProjectInfo = json::readFile($apiUrl, false);
        if(!is_array($onlineProjectInfo) || !is_array($onlineProjectInfo['projects'] ?? null)){
            mklog(2, 'Failed to read projects list');
            return false;
        }
        if(!in_array($projectName, $onlineProjectInfo['projects'], true)){
            mklog(2, 'The online info does not contain the project ' . $projectName);
            return false;
        }
        $localProjectsFile = self::libraryPath('_projects.json');
        $localProjectInfo = json::readFile($localProjectsFile, true, ["projects"=>[]]);
        if(!is_array($localProjectInfo) || !is_array($localProjectInfo['projects'] ?? null)){
            $localProjectInfo = ["projects"=>[]];
        }
        if(!in_array($projectName, $localProjectInfo['projects'], true)){
            $localProjectInfo['projects'][] = $projectName;
        }

        //Versions
        $onlineVersionInfo = json::readFile($apiUrl . "/" . $projectName, false);
        if(!is_array($onlineVersionInfo) || !is_array($onlineVersionInfo['versions'] ?? null)){
            mklog(2, 'Failed to read versions list for ' . $projectName);
            return false;
        }
        if(!in_array($version, $onlineVersionInfo['versions'], true)){
            mklog(2, 'The online info for ' . $projectName . ' does not contain the version ' . $version);
            return false;
        }
        $localVersionsFile = self::libraryPath($projectName . '.json');
        $localVersionInfo = json::readFile($localVersionsFile, true, ["versions"=>[]]);
        if(!is_array($localVersionInfo) || !is_array($localVersionInfo['versions'] ?? null)){
            $localVersionInfo = ["versions"=>[]];
        }
        if(!in_array($version, $localVersionInfo['versions'], true)){
            $localVersionInfo['versions'][] = $version;
        }

        //Builds
        $onlineBuildsInfo = self::getBuildsInfo($projectName, $version);
        if(!is_array($onlineBuildsInfo)){
            mklog(2, 'Failed to read builds list for ' . $projectName . '/' . $version);
            return false;
        }
        // The API lists builds as strings, e.g. "2662".
        if(!in_array((string) $build, array_map('strval', $onlineBuildsInfo['builds']['all']), true)){
            mklog(2, 'The online info for ' . $projectName . '/' . $version . ' does not contain the build ' . $build);
            return false;
        }
        $localBuildsFile = self::libraryPath($projectName, $version . '.json');
        $localBuildsInfo = json::readFile($localBuildsFile, true, ["builds"=>["all"=>[]]]);
        if(!is_array($localBuildsInfo) || !is_array($localBuildsInfo['builds']['all'] ?? null)){
            $localBuildsInfo = ["builds"=>["all"=>[]]];
        }
        if(!in_array((string) $build, array_map('strval', $localBuildsInfo['builds']['all']), true)){
            $localBuildsInfo['builds']['all'][] = $build;
        }

        //Specific build
        $buildInfo = json::readFile($apiUrl . "/" . $projectName . "/" . $version . "/" . $build, false);
        if(!is_array($buildInfo) || !is_string($buildInfo['md5'] ?? null)){
            mklog(2, 'Failed to read build info for ' . $projectName . '/' . $version . '/' . $build);
            return false;
        }
        if(isset($buildInfo['result']) && $buildInfo['result'] !== 'SUCCESS'){
            mklog(2, 'Build ' . $projectName . '/' . $version . '/' . $build . ' did not succeed (' . $buildInfo['result'] . '), not downloading it');
            return false;
        }

        $fileName = basename($jarPath);
        if(!downloader::downloadFile($apiUrl . "/" . $projectName . "/" . $version . "/" . $build . "/download", $jarPath)){
            mklog(2, 'Failed to download jar file for ' . $projectName . '/' . $version . '/' . $build);
            return false;
        }
        if(md5_file($jarPath) !== strtolower($buildInfo['md5'])){
            mklog(2, 'The md5 checksum for the file ' . $fileName . ' did not match the provided value');
            if(is_file($jarPath) && !unlink($jarPath)){
                mklog(2, 'Failed to delete corrupt file ' . $fileName);
            }
            return false;
        }

        json::writeFile($localProjectsFile, $localProjectInfo, true);
        json::writeFile($localVersionsFile, $localVersionInfo, true);
        json::writeFile($localBuildsFile, $localBuildsInfo, true);
        json::writeFile(self::libraryPath($projectName, $version, $build . '.json'), $buildInfo, true);

        return true;
    }
    public static function init():void{
        $defaultSettings = array(
            "apiUrl" => "https://api.purpurmc.org/v2",
            "libraryDir" => "mcservers" . DIRECTORY_SEPARATOR . "library" . DIRECTORY_SEPARATOR . "purpurmc"
        );
        foreach($defaultSettings as $settingName => $settingValue){
            if(!settings::isset($settingName) && !settings::set($settingName, $settingValue)){
                mklog(2, 'Failed to set default setting ' . $settingName);
            }
        }
    }
    public static function setSetting(string $settingName, mixed $settingValue, bool $overwrite):bool{
        return settings::set($settingName,$settingValue,$overwrite);
    }

    /**
     * Reads a version's build list: {"builds": {"latest": "2662", "all": ["2634", ...]}}.
     *
     * @return array|null The response, or null if it can't be read.
     */
    private static function getBuildsInfo(string $projectName, string $version):?array{
        if(!self::isValidName($projectName) || !self::isValidName($version)){
            return null;
        }
        $apiUrl = self::apiUrl();
        if($apiUrl === null){
            return null;
        }

        $buildsInfo = json::readFile($apiUrl . "/" . $projectName . "/" . $version);
        if(!is_array($buildsInfo) || !is_array($buildsInfo['builds']['all'] ?? null)){
            return null;
        }
        return $buildsInfo;
    }
    private static function apiUrl():?string{
        $apiUrl = settings::read("apiUrl");
        if(!is_string($apiUrl) || empty($apiUrl)){
            mklog(2, 'Failed to read apiUrl');
            return null;
        }
        return rtrim($apiUrl, '/');
    }
    /**
     * Where a build's jar is kept: <libraryDir>/<project>/<version>/<build>/download/<project>-<version>-<build>.jar
     */
    private static function jarFile(string $projectName, string $version, int $build):?string{
        if(!self::isValidName($projectName) || !self::isValidName($version) || $build < 0){
            return null;
        }
        return self::libraryPath($projectName, $version, (string) $build, 'download', $projectName . '-' . $version . '-' . $build . '.jar');
    }
    /**
     * Builds a path inside the library folder, using this platform's separator.
     *
     * @return string|null The path, or null if the libraryDir setting can't be read.
     */
    private static function libraryPath(string ...$parts):?string{
        $libraryDir = settings::read('libraryDir');
        if(!is_string($libraryDir) || empty($libraryDir)){
            mklog(2, 'Failed to read libraryDir');
            return null;
        }

        // A setting saved with Windows backslashes, which Linux would treat as part of the file name.
        if(PHP_OS_FAMILY !== 'Windows'){
            $libraryDir = str_replace('\\', '/', $libraryDir);
        }

        return rtrim($libraryDir, '\\/') . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $parts);
    }
    /**
     * Checks a project or version name is safe to put in a URL and a file name, e.g. "purpur" or "1.21.4".
     */
    private static function isValidName(string $name):bool{
        if(preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]*$/', $name) !== 1 || str_contains($name, '..')){
            mklog(2, "Invalid project or version name: $name");
            return false;
        }
        return true;
    }
}