<?php
/**
 * RAR archives on Windows (WinRAR) and Linux (RARLAB's rar from apt).
 * Creating .rar archives needs RAR itself. Extracting and testing fall back to the e_7zip package when RAR is not installed.
 */
class e_rar{
    // Used when the latest version can't be read from rarlab.com.
    private static $fallbackUrl = 'https://www.rarlab.com/rar/winrar-x64-723.exe';

    public static function init():void{
        // Questions need someone at a terminal. Unattended runs skip them,
        // and create(), extract() and test() just return false if RAR is missing.
        if(!sysenv::terminalInfo()['tty']){
            return;
        }

        if(!self::path()){
            if(PHP_OS_FAMILY === 'Windows'){
                echo "A package requires WinRAR to create .rar archives, do you want to install it? You will be asked for administrator access.\n";
            }
            else{
                echo "A package requires rar to create .rar archives, do you want to install it?\n";
            }
            if(user_input::yesNo()){
                self::install();
            }
        }
    }

    /**
     * Finds the rar command line executable.
     *
     * @return string|null The full path, or null if RAR is not installed.
     */
    public static function path():?string{
        if(PHP_OS_FAMILY === 'Windows'){
            foreach(['C:\\Program Files\\WinRAR\\Rar.exe','C:\\Program Files (x86)\\WinRAR\\Rar.exe'] as $path){
                if(is_file($path)){
                    return $path;
                }
            }
            return cmd::which('rar');
        }

        if($found = cmd::which('rar')){
            return $found;
        }
        foreach(['/usr/bin/rar','/usr/local/bin/rar'] as $path){
            if(is_file($path) && is_executable($path)){
                return $path;
            }
        }
        return null;
    }

    /**
     * Checks whether a bare rar command works.
     *
     * @return boolean Whether rar is on PATH.
     */
    public static function isRegistered():bool{
        return cmd::which('rar') !== null;
    }

    public static function install():bool{
        if(self::path()){
            mklog(1, "RAR already installed");
            return self::register();
        }

        if(!(PHP_OS_FAMILY === 'Windows' ? self::installWindows() : self::installLinux())){
            return false;
        }

        mklog(1, "Installed RAR");
        return self::register();
    }

    /**
     * Makes the rar command work, does nothing if it already does. Not needed by this package's own methods, which use the full path.
     *
     * @return boolean Whether rar is on PATH now.
     */
    public static function register():bool{
        if(self::isRegistered()){
            return true;
        }

        $exe = self::path();
        if(!$exe){
            mklog(3, "Cannot register rar on PATH: RAR is not installed");
            return false;
        }

        if(!cmd::addToPath($exe, 'rar')){
            return false;
        }

        mklog(1, "Registered rar on PATH");
        return true;
    }

    /**
     * Creates a .rar archive from a file or folder, a folder is stored with its own name at the top of the archive.
     * If the archive already exists the input is added to it. Never asks questions, returns false if RAR is not installed.
     *
     * @param string $inPath The file or folder to archive.
     * @param string $outRar The archive to create.
     * @return boolean Whether the archive was created.
     */
    public static function create(string $inPath, string $outRar):bool{
        if(!file_exists($inPath)){
            mklog(2, "Cannot archive $inPath: not found");
            return false;
        }

        $command = self::createCmd($inPath, $outRar);
        if(!$command){
            return false;
        }

        mklog(1, 'Creating rar of ' . $inPath);
        return self::run($command, "create $outRar");
    }

    /**
     * Gets the command create() would run.
     *
     * @param string $inPath The file or folder to archive.
     * @param string $outRar The archive to create.
     * @return string|null The command, or null if RAR is not installed.
     */
    public static function createCmd(string $inPath, string $outRar):?string{
        $exe = self::path();
        if(!$exe){
            mklog(2, 'Cannot create a rar archive: RAR is not installed');
            return null;
        }

        // a: add, -ep1: names start from the input itself (not its parent folders), -r: recurse into folders.
        return cmd::arg($exe) . ' a -ep1 -r ' . cmd::arg($outRar) . ' ' . cmd::arg($inPath);
    }

    /**
     * Extracts a .rar archive, keeping its folders. Existing files in the destination are overwritten.
     * Uses RAR when installed, otherwise 7zip through the e_7zip package. Never asks questions, returns false if neither is installed.
     *
     * @param string $archive The archive to extract.
     * @param string $destDir The folder to extract into, created if it doesn't exist.
     * @return boolean Whether the archive was extracted.
     */
    public static function extract(string $archive, string $destDir):bool{
        if(!is_file($archive)){
            mklog(2, "Cannot extract $archive: file not found");
            return false;
        }

        $exe = self::path();
        if($exe){
            if(!files::ensureFolder($destDir)){
                mklog(2, "Cannot extract $archive: failed to create $destDir");
                return false;
            }
            // x: extract with folders, -o+: overwrite existing files, -y: yes to all. rar needs the trailing separator to treat it as a folder.
            $dest = rtrim($destDir, '\\/') . DIRECTORY_SEPARATOR;
            return self::run(cmd::arg($exe) . ' x -o+ -y ' . cmd::arg($archive) . ' ' . cmd::arg($dest), "extract $archive");
        }

        if(class_exists('e_7zip') && e_7zip::path()){
            return e_7zip::extract($archive, $destDir);
        }

        mklog(2, "Cannot extract $archive: neither RAR nor 7zip is installed");
        return false;
    }

    /**
     * Checks a .rar archive's integrity. Uses RAR when installed, otherwise 7zip through the e_7zip package.
     * Never asks questions, returns false if neither is installed.
     *
     * @param string $archive The archive to test.
     * @return boolean Whether the archive is intact.
     */
    public static function test(string $archive):bool{
        if(!is_file($archive)){
            mklog(2, "Cannot test $archive: file not found");
            return false;
        }

        $exe = self::path();
        if($exe){
            return self::run(cmd::arg($exe) . ' t -y ' . cmd::arg($archive), "test $archive");
        }

        if(class_exists('e_7zip') && e_7zip::path()){
            return e_7zip::test($archive);
        }

        mklog(2, "Cannot test $archive: neither RAR nor 7zip is installed");
        return false;
    }

    private static function run(string $command, string $action):bool{
        exec($command . ' 2>&1', $out, $code);

        // 0 = ok, 1 = non fatal warning, 2+ = real error.
        if($code > 1){
            mklog(3, "RAR failed to $action (exit $code):\n" . implode("\n", array_slice($out, -10)));
            return false;
        }
        if($code === 1){
            mklog(2, "RAR finished $action with warnings:\n" . implode("\n", array_slice($out, -10)));
        }
        return true;
    }

    //Windows
    private static function installWindows():bool{
        $url = self::latestWindowsUrl();

        $tmp = 'temp\\e_rar';
        if(!files::ensureFolder($tmp)){
            mklog(3, "Failed to ensure temporary download directory");
            return false;
        }
        $installer = $tmp . '\\' . basename($url);
        @unlink($installer); // left over from an earlier failed run, downloadFile won't overwrite it

        if(!downloader::downloadFile($url, $installer)){
            @unlink($installer);
            return false;
        }

        // Elevated processes start in System32, so the installer needs its full path.
        mklog(1, "Installing WinRAR, accept the administrator prompt to continue");
        $code = windowscmd::runElevated(realpath($installer), ['/s']);
        @unlink($installer);

        if($code === 1223){
            mklog(2, "WinRAR install was cancelled at the administrator prompt");
            return false;
        }
        if(!self::path()){
            mklog(3, "Failed to install WinRAR (installer exit $code)");
            return false;
        }
        return true;
    }

    /**
     * Reads the newest English 64-bit WinRAR release from rarlab.com, falling back to a known version.
     */
    private static function latestWindowsUrl():string{
        $curl = curl_init('https://www.rarlab.com/download.htm');
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 15,
        ]);
        $html = curl_exec($curl);

        // Matches winrar-x64-723.exe but not betas (winrar-x64-730b2.exe) or other languages (winrar-x64-723de.exe).
        if(is_string($html) && preg_match_all('#/rar/winrar-x64-(\d+)\.exe#', $html, $m)){
            return 'https://www.rarlab.com/rar/winrar-x64-' . max(array_map('intval', $m[1])) . '.exe';
        }

        mklog(2, "Could not read the latest WinRAR version from rarlab.com, using " . basename(self::$fallbackUrl));
        return self::$fallbackUrl;
    }

    //Linux
    private static function installLinux():bool{
        if(!cmd::which('apt-get')){
            mklog(3, "Automatic RAR install needs apt (Ubuntu/Debian), please install rar with your package manager");
            return false;
        }
        if(!is_admin::check()){
            mklog(1, "Installing rar needs root, you may be asked for your sudo password");
        }

        // The rar package is RARLAB's own Linux build, from Ubuntu's multiverse (Debian: non-free).
        if(!linuxcmd::aptInstall('rar') || !self::path()){
            mklog(3, "Failed to install rar with apt, check the multiverse (Ubuntu) or non-free (Debian) component is enabled");
            return false;
        }
        return true;
    }
}
