-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `bank`
--

-- --------------------------------------------------------

--
-- Table structure for table `accounts`
--

CREATE TABLE `accounts` (
  `Account_ID` varchar(20) NOT NULL,
  `User_ID` int(11) NOT NULL,
  `Current_Balance` decimal(15,2) DEFAULT 0.00,
  `Account_Type` enum('Savings','Checking','Student') NOT NULL,
  `Status` enum('Active','Inactive') DEFAULT 'Active'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `accounts`
--
-- SYS-00000 is the internal system ledger owned by the admin.
-- It is the source account recorded for customer deposits.
--

INSERT INTO `accounts` (`Account_ID`, `User_ID`, `Current_Balance`, `Account_Type`, `Status`) VALUES
('AC-10001', 1, 50000.00, 'Savings', 'Active'),
('SYS-00000', 2, 1000000.00, 'Checking', 'Active');

-- --------------------------------------------------------

--
-- Table structure for table `transactions`
--

CREATE TABLE `transactions` (
  `Transaction_ID` int(11) NOT NULL,
  `Sender_Account` varchar(20) DEFAULT NULL,
  `Receiver_Account` varchar(20) NOT NULL,
  `Amount` decimal(15,2) NOT NULL,
  `Transaction_Type` enum('Deposit','Withdrawal','Transfer') NOT NULL,
  `Status` enum('Pending','Completed','Failed') DEFAULT 'Completed',
  `Timestamp` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `transactions`
--
-- Deposits total exactly 50,000.00, matching AC-10001's balance.
--

INSERT INTO `transactions` (`Transaction_ID`, `Sender_Account`, `Receiver_Account`, `Amount`, `Transaction_Type`, `Status`, `Timestamp`) VALUES
(1, 'SYS-00000', 'AC-10001', 30000.00, 'Deposit', 'Completed', '2026-06-25 09:00:00'),
(2, 'SYS-00000', 'AC-10001', 15000.00, 'Deposit', 'Completed', '2026-06-26 10:15:00'),
(3, 'SYS-00000', 'AC-10001', 5000.00, 'Deposit', 'Completed', '2026-06-29 14:30:00');

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `User_ID` int(11) NOT NULL,
  `Name` varchar(100) NOT NULL,
  `Email` varchar(100) NOT NULL,
  `Phone` varchar(20) DEFAULT NULL,
  `Address` varchar(255) DEFAULT NULL,
  `Password_Hash` varchar(255) NOT NULL,
  `Role` enum('Customer','Admin') DEFAULT 'Customer',
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Dumping data for table `users`
--
-- Demo login credentials:
--   Admin:     admin@bankashkona.com   /  Admin@123
--   Customer:  rahim@gmail.com         /  Customer@123
--

INSERT INTO `users` (`User_ID`, `Name`, `Email`, `Phone`, `Address`, `Password_Hash`, `Role`, `Created_At`) VALUES
(1, 'Rahim Uddin', 'rahim@gmail.com', '01711111111', 'House 12, Road 5, Block C, Ashkona, Dhaka', '$2y$10$UvoI8UiA/24G5HTMBNEE..tpJKULO.qc/ASgl4xlC8H53RyQ8HPUe', 'Customer', '2026-06-25 09:20:48'),
(2, 'Master Admin', 'admin@bankashkona.com', '01999999999', 'Head Office, Ashkona, Dhaka', '$2y$10$UnPoSBNZgJDbawD7wZMx2eas46lyAAWKlE523ICZi5H4NPB9xXVEe', 'Admin', '2026-06-25 09:42:29');

-- --------------------------------------------------------

--
-- Table structure for table `card_requests`
--

CREATE TABLE `card_requests` (
  `Request_ID` int(11) NOT NULL,
  `User_ID` int(11) NOT NULL,
  `Full_Name` varchar(100) NOT NULL,
  `Email` varchar(100) NOT NULL,
  `Phone` varchar(20) NOT NULL,
  `Card_Type` enum('Debit','Credit') NOT NULL,
  `Card_Variant` enum('Classic','Gold','Platinum') NOT NULL DEFAULT 'Classic',
  `Address` varchar(255) DEFAULT NULL,
  `Status` enum('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- --------------------------------------------------------

--
-- Table structure for table `loan_requests`
--

CREATE TABLE `loan_requests` (
  `Request_ID` int(11) NOT NULL,
  `User_ID` int(11) NOT NULL,
  `Full_Name` varchar(100) NOT NULL,
  `Email` varchar(100) NOT NULL,
  `Phone` varchar(20) NOT NULL,
  `Loan_Type` enum('Personal','Home','Car','Business','Student') NOT NULL,
  `Loan_Amount` decimal(15,2) NOT NULL,
  `Duration_Months` int(11) NOT NULL,
  `Monthly_Income` decimal(15,2) DEFAULT NULL,
  `Employment_Status` enum('Employed','Self-Employed','Business Owner','Student') NOT NULL DEFAULT 'Employed',
  `Address` varchar(255) DEFAULT NULL,
  `Status` enum('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
  `Disbursed_At` datetime DEFAULT NULL,
  `Created_At` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

--
-- Indexes for dumped tables
--

--
-- Indexes for table `accounts`
--
ALTER TABLE `accounts`
  ADD PRIMARY KEY (`Account_ID`),
  ADD KEY `User_ID` (`User_ID`);

--
-- Indexes for table `transactions`
--
ALTER TABLE `transactions`
  ADD PRIMARY KEY (`Transaction_ID`),
  ADD KEY `Sender_Account` (`Sender_Account`),
  ADD KEY `Receiver_Account` (`Receiver_Account`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`User_ID`),
  ADD UNIQUE KEY `Email` (`Email`);

--
-- Indexes for table `card_requests`
--
ALTER TABLE `card_requests`
  ADD PRIMARY KEY (`Request_ID`),
  ADD KEY `User_ID` (`User_ID`);

--
-- Indexes for table `loan_requests`
--
ALTER TABLE `loan_requests`
  ADD PRIMARY KEY (`Request_ID`),
  ADD KEY `User_ID` (`User_ID`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `transactions`
--
ALTER TABLE `transactions`
  MODIFY `Transaction_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=4;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `User_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=3;

--
-- AUTO_INCREMENT for table `card_requests`
--
ALTER TABLE `card_requests`
  MODIFY `Request_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;

--
-- AUTO_INCREMENT for table `loan_requests`
--
ALTER TABLE `loan_requests`
  MODIFY `Request_ID` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=1;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `accounts`
--
ALTER TABLE `accounts`
  ADD CONSTRAINT `accounts_ibfk_1` FOREIGN KEY (`User_ID`) REFERENCES `users` (`User_ID`) ON DELETE CASCADE;

--
-- Constraints for table `transactions`
--
ALTER TABLE `transactions`
  ADD CONSTRAINT `transactions_ibfk_1` FOREIGN KEY (`Sender_Account`) REFERENCES `accounts` (`Account_ID`),
  ADD CONSTRAINT `transactions_ibfk_2` FOREIGN KEY (`Receiver_Account`) REFERENCES `accounts` (`Account_ID`);

--
-- Constraints for table `card_requests`
--
ALTER TABLE `card_requests`
  ADD CONSTRAINT `card_requests_ibfk_1` FOREIGN KEY (`User_ID`) REFERENCES `users` (`User_ID`) ON DELETE CASCADE;

--
-- Constraints for table `loan_requests`
--
ALTER TABLE `loan_requests`
  ADD CONSTRAINT `loan_requests_ibfk_1` FOREIGN KEY (`User_ID`) REFERENCES `users` (`User_ID`) ON DELETE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
