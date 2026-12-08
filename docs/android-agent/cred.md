PS D:\workspace\device-monitoring\android-agent> New-Item -ItemType Directory D:\keystores -Force
>> & "C:\Program Files\Android\Android Studio1\jbr\bin\keytool.exe" -genkeypair -v -keystore D:\keystores\deviceagent-release.jks -alias deviceagent -keyalg RSA -keysize 2048 -validity 10000


    Directory: D:\


Mode                 LastWriteTime         Length Name
----                 -------------         ------ ----
d-----        08-12-2026  09:48 AM                keystores
Enter keystore password:

Re-enter new password: 

Enter the distinguished name. Provide a single dot (.) to leave a sub-component empty or press ENTER to use the default value in braces.
What is your first and last name?
  [Unknown]:  Device MOnitoring
What is the name of your organizational unit?
  [Unknown]:  Anhet Technologies
What is the name of your organization?
  [Unknown]:  Anhet Technologies
What is the name of your City or Locality?
  [Unknown]:  Bangalore
What is the name of your State or Province?
  [Unknown]:  Karnataka
What is the two-letter country code for this unit?
  [Unknown]:  IN
Is CN=Device MOnitoring, OU=Anhet Technologies, O=Anhet Technologies, L=Bangalore, ST=Karnataka, C=IN correct?
  [no]:  yes

Generating 2048-bit RSA key pair and self-signed certificate (SHA384withRSA) with a validity of 10,000 days
        for: CN=Device MOnitoring, OU=Anhet Technologies, O=Anhet Technologies, L=Bangalore, ST=Karnataka, C=IN
[Storing D:\keystores\deviceagent-release.jks]