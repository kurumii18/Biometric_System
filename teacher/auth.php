<?php
session_start(); require_once '../config/db_conn.php';
require_once '../includes/teacher-profile-schema.php'; ensureTeacherProfileColumns($conn);
if($_SERVER['REQUEST_METHOD']!=='POST'){$_SESSION['teacher-login-error']='Please sign in using the form below.';header('Location: login.php');exit;}
if(!hash_equals($_SESSION['csrf_token']??'',$_POST['csrf_token']??'')){$_SESSION['teacher-login-error']='Your sign-in session expired. Please try again.';header('Location: login.php');exit;}
$username=trim($_POST['username']??'');$password=$_POST['password']??'';$stmt=$conn->prepare("SELECT TEACHER_ID,TEACHER_USER,TEACHER_PASS,TEACHER_NAME,SECTION,MUST_CHANGE_PASSWORD FROM teachers WHERE TEACHER_USER=? AND TEACHER_STATUS='Active' LIMIT 1");$stmt->bind_param('s',$username);$stmt->execute();$teacher=$stmt->get_result()->fetch_assoc();
if(!$teacher||!password_verify($password,$teacher['TEACHER_PASS'])){$_SESSION['teacher-login-error']='Invalid email or password.';header('Location: login.php');exit;}
session_regenerate_id(true);$_SESSION['is-authenticated']=true;$_SESSION['user-role']='teacher';$_SESSION['teacher-id']=$teacher['TEACHER_ID'];$_SESSION['teacher-name']=$teacher['TEACHER_NAME'];$_SESSION['teacher-section']=$teacher['SECTION'];header('Location: ' . ($teacher['MUST_CHANGE_PASSWORD'] ? 'settings.php' : 'students.php'));
