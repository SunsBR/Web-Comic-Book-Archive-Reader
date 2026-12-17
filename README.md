Web-Comic-Book-Archive-Reader
=============================

Original: https://github.com/auroris/Web-Comic-Book-Archive-Reader

A reader for Comic Book Archive (CBZ) files written in PHP and Javascript.

To use: download index.htm and ComicService.php to a web-accessable directory of your choice.

Copy cbz files into the same directory. Then browse to it with your web browser.


### Options ###
  - limit images per page.
  - witdh 100% or original size
  - convert webp to png or jpeg
  - recompress everything as jpeg with configurable quality
  - seamless vertical image gap
  
### Added ###
  - autodetection of CBZ CBR CB7 (dont relly on extension, a rar as CBZ will work)
  - Navigation , prev, next, jump to
  - Save last page read and resume back
  

### Dependencies ###
  - Most have fail backs.
  - 7zr
  - unrar (from original rar website)
  - cjpeg (to convert to jpeg) Backup(PHP GD)


### Versions ###
  - www separate html+php
  - standalone-php One PHP file serve the html and cbz files
  - www-subdir - two files, but will search cbz in subfolders
